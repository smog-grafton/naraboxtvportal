<?php

namespace App\Http\Controllers\Api;

use App\Events\UserRegistered;
use App\Http\Controllers\Controller;
use App\Models\EmailVerificationCode;
use App\Models\PasswordReset;
use App\Models\PhoneVerificationCode;
use App\Models\Role;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserSubscription;
use App\Models\WebBridgeToken;
use App\Services\AccountSecurityService;
use App\Services\AuthSessionService;
use App\Services\EmailService;
use App\Services\FrontendUrlService;
use App\Services\IoTeCService;
use App\Services\PartnerApplicationService;
use App\Services\PartnerAttributionService;
use App\Services\PartnerDiscoveryService;
use App\Services\RegistrationSecurityService;
use App\Services\SmsService;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

/**
 * @group Authentication
 *
 * Register, login, profile, OAuth, password reset, and email verification.
 */
class AuthController extends Controller
{
    public function __construct(
        private readonly AuthSessionService $authSessions,
        private readonly RegistrationSecurityService $registrationSecurity,
        private readonly AccountSecurityService $accountSecurity,
        private readonly FrontendUrlService $frontendUrls,
    ) {}

    protected function normalizeBridgeNextPath(?string $candidate): string
    {
        $value = trim((string) ($candidate ?? ''));
        if ($value === '') {
            return '/subscriptions';
        }

        if (preg_match('/^https?:\/\//i', $value)) {
            try {
                $parts = parse_url($value);
                $path = $parts['path'] ?? '/subscriptions';
                $query = isset($parts['query']) ? ('?'.$parts['query']) : '';
                $fragment = isset($parts['fragment']) ? ('#'.$parts['fragment']) : '';
                $value = $path.$query.$fragment;
            } catch (\Throwable) {
                return '/subscriptions';
            }
        }

        if (! str_starts_with($value, '/')) {
            $value = '/'.$value;
        }

        // Prevent path traversal / protocol-like values in "next".
        if (str_contains($value, '..') || str_contains($value, '\\') || str_starts_with($value, '//')) {
            return '/subscriptions';
        }

        return Str::limit($value, 500, '');
    }

    /**
     * Build a consistent authentication response payload.
     */
    protected function buildAuthPayload(User $user, string|array $token, string $provider, bool $isNewUser = false, bool $requiresVerification = false): array
    {
        $session = is_array($token) ? $token : ['token' => $token];

        return array_merge([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'auth_methods' => $this->authMethods($user),
                'avatar' => $user->avatar,
                'plan' => $user->plan,
                'planStatus' => $user->plan_status,
                'renewalDate' => $user->renewal_date?->format('Y-m-d'),
                'emailVerified' => (bool) $user->email_verified_at,
                'role' => $user->role ? $user->role->name : 'customer',
                'is_creator' => $user->isCreator(),
                'has_creator_workspace' => $user->hasCreatorWorkspace(),
                'is_partner' => $user->isPartner(),
                'has_partner_workspace' => $user->isPartner(),
                'account_status' => $user->account_status ?? 'ACTIVE',
                'risk_level' => $user->risk_level ?? 'NORMAL',
                'partner_profile' => $user->partnerProfile ? [
                    'id' => $user->partnerProfile->id,
                    'display_name' => $user->partnerProfile->display_name,
                    'slug' => $user->partnerProfile->slug,
                    'referral_code' => $user->partnerProfile->referral_code,
                    'status' => $user->partnerProfile->status,
                ] : null,
                'creator_application' => $this->formatCreatorApplication($user),
            ],
            'token' => $session['token'],
            'auth_provider' => $provider,
            'is_new_user' => $isNewUser,
            'requires_verification' => $requiresVerification,
        ], array_intersect_key($session, array_flip([
            'refresh_token',
            'access_token_expires_at',
            'refresh_token_expires_at',
            'session_id',
        ])));
    }

    /** Sign-in methods currently linked to this account. */
    protected function authMethods(User $user): array
    {
        $methods = [];
        if ($user->email && ! str_ends_with(strtolower($user->email), '@phone-auth.local')) $methods[] = 'email';
        if ($user->phone) $methods[] = 'phone';
        foreach ($user->socialAccounts()->orderBy('provider')->pluck('provider')->unique() as $provider) {
            if (in_array($provider, ['google', 'apple'], true)) $methods[] = $provider;
        }
        if ($user->password_set_at) $methods[] = 'password';

        return array_values(array_unique($methods));
    }

    /**
     * When true, registration queues email verification and phone auth uses SMS OTP.
     * When false (MVP default), users get a token immediately without codes.
     */
    protected function verificationCodesRequired(): bool
    {
        return (bool) config('api.require_verification_codes', false);
    }

    /**
     * Register a new user
     *
     * With {@see verificationCodesRequired()} false (MVP): creates a verified account and returns a token.
     * When true: creates an unverified account and emails a 6-digit code (no token until {@see verifyEmail}).
     */
    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'nullable|string|email|max:255',
            'password' => 'required|string|min:8|confirmed',
            'phone' => 'nullable|string|max:255',
            'partner_referral_code' => 'nullable|string|max:64',
            'partner_campaign' => 'nullable|string|max:128',
            'discovery_source' => 'nullable|string|max:64',
            'partner_click_id' => 'nullable|uuid',
            'partner_interest' => 'sometimes|boolean',
        ]);

        $validator->after(function ($v) use ($request) {
            $email = trim((string) $request->input('email', ''));
            $phone = trim((string) $request->input('phone', ''));
            if ($email === '' && $phone === '') {
                $v->errors()->add('email', 'Email or phone is required.');
                $v->errors()->add('phone', 'Email or phone is required.');
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors(),
            ], 422);
        }

        if ($request->filled('partner_referral_code')) {
            [$referralPartner, $referralCampaign] = app(PartnerAttributionService::class)->resolve(
                (string) $request->input('partner_referral_code'),
                $request->filled('partner_campaign') ? (string) $request->input('partner_campaign') : null
            );
            if (! $referralPartner
                || ! $referralPartner->isActiveAt()
                || ($referralCampaign && ! $referralCampaign->isActiveAt())) {
                $assistance = app(PartnerDiscoveryService::class)->assistReferralCode(
                    (string) $request->input('partner_referral_code')
                );

                return response()->json([
                    'error' => 'Referral code not found',
                    'messages' => [
                        'partner_referral_code' => ['Choose a suggested referral code or check the spelling.'],
                    ],
                    'suggestions' => $assistance['suggestions']->map(fn ($partner): array => [
                        'display_name' => $partner->display_name,
                        'referral_code' => $partner->referral_code,
                    ])->values(),
                ], 422);
            }
        }

        $emailIn = trim((string) $request->input('email', ''));
        $phoneRaw = trim((string) $request->input('phone', ''));
        $phoneNorm = $phoneRaw !== '' ? IoTeCService::normalizePhone($phoneRaw) : null;

        if ($response = $this->registrationSecurity->registration($request, array_filter([
            'DISPLAY_NAME' => $request->input('name'),
            'EMAIL' => $emailIn,
            'PHONE' => $phoneNorm,
        ]))) {
            return $response;
        }

        if ($emailIn !== '') {
            $emailNorm = strtolower($emailIn);
            $existing = User::whereRaw('LOWER(TRIM(email)) = ?', [$emailNorm])->first();
            if ($existing) {
                // Point people at the way back in rather than a dead end. A
                // password is never attached here: only the reset email proves
                // ownership of an account that was started with Google/Apple.
                $social = $existing->socialAccounts()->whereIn('provider', ['google', 'apple'])->orderBy('id')->value('provider');
                $label = $social === 'apple' ? 'Apple' : ($social ? 'Google' : null);

                return response()->json([
                    'error' => $label && ! $existing->password_set_at
                        ? "You already have a NaraBox account with this email. Continue with {$label}, or use “Forgot password?” to add a password to it."
                        : 'You already have a NaraBox account with this email. Sign in instead, or reset your password.',
                    'code' => 'ACCOUNT_EXISTS',
                    'alternative_providers' => $social ? [$social] : [],
                ], 422);
            }
        }

        if ($phoneNorm !== null && User::where('phone', $phoneNorm)->exists()) {
            return response()->json([
                'error' => 'Phone number already registered',
                'messages' => ['phone' => ['This phone number is already in use.']],
            ], 422);
        }

        if ($phoneNorm !== null && $phoneRaw !== '' && $phoneRaw !== $phoneNorm) {
            if (User::where('phone', $phoneRaw)->exists()) {
                return response()->json([
                    'error' => 'Phone number already registered',
                    'messages' => ['phone' => ['This phone number is already in use.']],
                ], 422);
            }
        }

        $customerRole = Role::where('name', 'customer')->first();
        if (! $customerRole) {
            return response()->json([
                'error' => 'Customer role not found',
            ], 500);
        }

        $emailToStore = $emailIn !== '' ? $emailIn : null;
        if ($emailToStore === null) {
            $digits = preg_replace('/\D/', '', $phoneNorm ?? $phoneRaw) ?: 'x';
            $emailToStore = 'phone_'.$digits.'@phone-auth.local';
            $suffix = 0;
            while (User::where('email', $emailToStore)->exists()) {
                $suffix++;
                $emailToStore = 'phone_'.$digits.'_'.$suffix.'@phone-auth.local';
            }
        }

        $phoneOnlyRegister = $emailIn === '';

        $user = User::create([
            'name' => $request->name,
            'email' => $emailToStore,
            'password' => Hash::make($request->password),
            'password_set_at' => now(),
            'phone' => $phoneNorm ?? ($phoneRaw !== '' ? $phoneRaw : null),
            'role_id' => $customerRole->id,
            'plan' => 'FREE',
            'plan_status' => 'NONE',
            'email_verified_at' => ($this->verificationCodesRequired() && ! $phoneOnlyRegister) ? null : now(),
        ]);
        $this->registrationSecurity->stampNewUser($user, $request);
        app(PartnerAttributionService::class)->attributeFromRequest($user, $request, 'registration_selection');
        if ($request->boolean('partner_interest')) {
            app(PartnerApplicationService::class)->apply($user, ['display_name' => $user->name]);
        }

        if (! $this->verificationCodesRequired() || $phoneOnlyRegister) {
            $token = $this->authSessions->issue($user, 'app');

            event(new UserRegistered($user));

            return response()->json([
                'message' => 'Registration successful',
                'data' => $this->buildAuthPayload($user, $token, 'email', true, false),
            ], 201);
        }

        $verificationCode = EmailVerificationCode::createForEmail($user->email);
        $emailSent = EmailService::sendVerificationCode($user->email, $verificationCode->code);

        if (! $emailSent) {
            $user->delete();

            return response()->json([
                'error' => 'Failed to send verification email. Check mail configuration.',
            ], 500);
        }

        return response()->json([
            'message' => 'We sent a 6-digit code to your email. Enter it to activate your account.',
            'data' => [
                'email' => $user->email,
                'requires_verification' => true,
            ],
        ], 201);
    }

    /**
     * Verify email with code
     */
    public function verifyEmail(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'code' => 'required|string|size:6',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors(),
            ], 422);
        }

        $verificationCode = EmailVerificationCode::where('email', $request->email)
            ->where('code', $request->code)
            ->where('used', false)
            ->first();

        if (! $verificationCode || ! $verificationCode->isValid()) {
            return response()->json([
                'error' => 'Invalid or expired verification code',
            ], 422);
        }

        // Mark code as used
        $verificationCode->update(['used' => true]);

        // Verify user
        $user = User::where('email', $request->email)->first();
        if (! $user) {
            return response()->json([
                'error' => 'User not found',
            ], 404);
        }

        $user->update([
            'email_verified_at' => now(),
        ]);

        event(new UserRegistered($user));

        // Generate token
        $token = $this->authSessions->issue($user, 'app');

        return response()->json([
            'message' => 'Email verified successfully',
            'data' => $this->buildAuthPayload($user, $token, 'email', false, false),
        ]);
    }

    /**
     * Resend verification code
     */
    public function resendVerificationCode(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors(),
            ], 422);
        }

        $user = User::where('email', $request->email)->first();
        if (! $user) {
            return response()->json([
                'error' => 'User not found',
            ], 404);
        }

        if ($user->email_verified_at) {
            return response()->json([
                'error' => 'Email already verified',
            ], 422);
        }

        // Generate new code
        $verificationCode = EmailVerificationCode::createForEmail($user->email);

        $emailSent = EmailService::sendVerificationCode($user->email, $verificationCode->code);

        if (! $emailSent) {
            return response()->json([
                'error' => 'Failed to send verification email',
            ], 500);
        }

        return response()->json([
            'message' => 'Verification code resent successfully',
        ]);
    }

    /**
     * Login user with email and password
     */
    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'identifier' => 'nullable|string|max:255',
            'email' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:255',
            'password' => 'required|string',
        ]);

        $validator->after(function ($v) use ($request) {
            $email = trim((string) $request->input('identifier', $request->input('email', '')));
            $phone = trim((string) $request->input('phone', ''));
            if ($email === '' && $phone === '') {
                $v->errors()->add('email', 'Email or phone is required.');
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors(),
            ], 422);
        }

        $user = null;
        $identifier = trim((string) $request->input('identifier', $request->input('email', '')));
        $phoneRaw = trim((string) $request->input('phone', ''));

        if ($identifier !== '' && filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            $emailNorm = strtolower($identifier);
            $user = User::whereRaw('LOWER(TRIM(email)) = ?', [$emailNorm])->first();
        } elseif ($identifier !== '' || $phoneRaw !== '') {
            $user = $this->findUserByPhone($identifier !== '' ? $identifier : $phoneRaw);
        }

        // This deliberate guidance is rate-limited at the route. It avoids
        // sending new customers through a dead-end “invalid credentials”
        // message, while still never returning profile details.
        if (! $user) {
            return response()->json([
                'message' => 'No NaraBox account matches that email address or phone number. Create an account to get started.',
                'code' => 'ACCOUNT_NOT_FOUND',
            ], 404);
        }

        if (! Hash::check($request->password, $user->password)) {
            // Google/Apple and a password are equal ways into one account: a
            // wrong password is only ever "wrong password". We never tell
            // the viewer their account is locked to a social button; we offer
            // the linked button as an alternative, and a reset link adds (or
            // replaces) a password for accounts that were started with Google.
            $providers = $user->socialAccounts()
                ->whereIn('provider', ['google', 'apple'])
                ->orderBy('id')
                ->pluck('provider')
                ->unique()
                ->values()
                ->all();
            $hasPassword = (bool) $user->password_set_at;
            $label = in_array('google', $providers, true) ? 'Google' : (in_array('apple', $providers, true) ? 'Apple' : null);

            $message = match (true) {
                $label !== null && ! $hasPassword => "That password doesn't match. You can continue with {$label}, or use “Forgot password?” to set a password for this account.",
                $label !== null => "That password is not correct. Try again, continue with {$label}, or reset your password.",
                default => 'That password is not correct. Try again or reset your password.',
            };

            return response()->json([
                'message' => $message,
                'code' => 'INVALID_PASSWORD',
                'alternative_providers' => $providers,
                'password_set' => $hasPassword,
            ], 401);
        }

        // A successful password login is authoritative even if the account was
        // first created through Google or Apple. This also records legacy users
        // who previously set a password before this flag existed.
        if (! $user->password_set_at) {
            $user->forceFill(['password_set_at' => now()])->save();
        }

        if ($response = $this->registrationSecurity->login($request, $user, array_filter([
            'DISPLAY_NAME' => $user->name,
            'EMAIL' => $user->email,
            'PHONE' => $user->phone,
        ]))) {
            return $response;
        }

        // Allow login even if email is not verified, but mark it
        // Frontend will handle showing verification prompt

        // Existing accounts may have visited a partner link before signing in.
        // The attribution service is immutable: it returns an existing owner
        // and only uses a unique, unexpired recovery candidate otherwise.
        app(PartnerAttributionService::class)->attributeFromRequest($user, $request, 'login_recovery');

        // Generate token
        $token = $this->authSessions->issue($user, 'app');

        return response()->json([
            'message' => 'Login successful',
            'data' => $this->buildAuthPayload(
                $user,
                $token,
                'email',
                false,
                $this->verificationCodesRequired() && ! $user->email_verified_at,
            ),
        ]);
    }

    /** Match common Ugandan MSISDN spellings against existing stored forms. */
    protected function findUserByPhone(string $input): ?User
    {
        $digits = preg_replace('/\\D+/', '', $input) ?? '';
        if ($digits === '') return null;

        if (str_starts_with($digits, '256')) $national = substr($digits, 3);
        elseif (str_starts_with($digits, '0')) $national = substr($digits, 1);
        else $national = $digits;

        $canonical = '256'.$national;
        $forms = array_values(array_unique(array_filter([
            $input, $digits, $canonical, '+'.$canonical, '0'.$national, $national,
        ])));

        $compact = array_values(array_unique(array_filter([$canonical, '0'.$national, $national])));

        return User::query()->where(function ($query) use ($forms, $compact) {
            $query->whereIn('phone', $forms)
                ->orWhereRaw("TRIM(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')) IN (".implode(',', array_fill(0, count($compact), '?')).')', $compact);
        })->first();
    }

    /**
     * Get current authenticated user
     */
    public function me(Request $request)
    {
        $user = Auth::user();

        if (! $user) {
            return response()->json([
                'error' => 'Unauthorized',
            ], 401);
        }

        // Ordinary account reads never mutate entitlement state. The ledger
        // resolver is shared with playback and is the only authority here.
        $entitlement = app(\App\Services\SubscriptionEntitlementService::class)->resolve($user);
        $activeSubscription = $entitlement['subscription'];

        // Check for pending subscription payment
        $pendingSubscription = \App\Models\PaymentTransaction::where('user_id', $user->id)
            ->where('type', 'SUBSCRIPTION')
            ->where('status', 'PENDING')
            ->with('subscriptionPlan')
            ->latest()
            ->first();

        // Determine plan display name and status
        $planDisplayName = $entitlement['plan_name'];
        $planStatus = $entitlement['effective_status'];
        $renewalDate = $entitlement['expires_at'] ? now()->parse($entitlement['expires_at'])->format('Y-m-d') : null;

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'auth_methods' => $this->authMethods($user),
                'avatar' => $user->avatar,
                'plan' => $planDisplayName,
                'planStatus' => $planStatus,
                'renewalDate' => $renewalDate,
                'emailVerified' => (bool) $user->email_verified_at,
                'pendingSubscription' => $pendingSubscription ? [
                    'plan' => $pendingSubscription->subscriptionPlan->name ?? 'Unknown',
                    'status' => 'PENDING',
                    'transaction_ref' => $pendingSubscription->transaction_ref,
                ] : null,
                'entitlement' => collect($entitlement)->except('subscription')->all(),
                'role' => $user->role ? $user->role->name : 'customer',
                'is_creator' => $user->isCreator(),
                'has_creator_workspace' => $user->hasCreatorWorkspace(),
                'is_partner' => $user->isPartner(),
                'has_partner_workspace' => $user->isPartner(),
                'partner_profile' => $user->partnerProfile ? [
                    'id' => $user->partnerProfile->id,
                    'display_name' => $user->partnerProfile->display_name,
                    'slug' => $user->partnerProfile->slug,
                    'referral_code' => $user->partnerProfile->referral_code,
                    'status' => $user->partnerProfile->status,
                ] : null,
                'creator_application' => $this->formatCreatorApplication($user),
            ],
        ])->header('Cache-Control', 'private, no-store')
            ->header('Vary', 'Authorization, X-NaraBox-Platform');
    }

    /**
     * Exchange a refresh token for a newly rotated session. A refresh token is
     * one-time use so parallel client requests cannot keep replaying it.
     */
    public function refresh(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'refresh_token' => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'A refresh token is required.',
                'code' => 'INVALID_REFRESH_TOKEN',
            ], 401);
        }

        $rotated = $this->authSessions->rotate((string) $request->input('refresh_token'));
        if (! $rotated) {
            return response()->json([
                'error' => 'This session has expired. Sign in again.',
                'code' => 'INVALID_REFRESH_TOKEN',
            ], 401);
        }
        if ($response = $this->accountSecurity->blockingResponse($rotated['user'])) {
            $this->accountSecurity->revokeSessions($rotated['user']);

            return $response;
        }

        return response()->json([
            'message' => 'Session refreshed',
            'data' => $this->buildAuthPayload(
                $rotated['user'],
                $rotated['session'],
                'refresh',
                false,
                false,
            ),
        ]);
    }

    private function formatCreatorApplication(\App\Models\User $user): ?array
    {
        $application = $user->creatorApplication;
        if (! $application) {
            return null;
        }
        $pendingRequestId = $application->informationRequests()
            ->whereIn('status', ['open', 'needs_changes'])
            ->latest()
            ->value('id');

        return [
            'id' => $application->id,
            'creator_type' => $application->creator_type,
            'display_name' => $application->display_name,
            'status' => $application->status,
            'rejection_reason' => $application->rejection_reason,
            'submitted_at' => $application->submitted_at?->toIso8601String(),
            'resubmitted_at' => $application->resubmitted_at?->toIso8601String(),
            'reviewed_at' => $application->reviewed_at?->toIso8601String(),
            'pending_request_id' => $pendingRequestId,
            'action_url' => $pendingRequestId
                ? "/creator/application?request={$pendingRequestId}"
                : '/creator/application',
        ];
    }

    /**
     * Update user profile
     */
    public function updateProfile(Request $request)
    {
        $user = Auth::user();

        if (! $user) {
            return response()->json([
                'error' => 'Unauthorized',
            ], 401);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|string|email|max:255|unique:users,email,'.$user->id,
            'phone' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors(),
            ], 422);
        }

        $profile = $request->only(['name', 'email', 'phone']);
        if (array_key_exists('phone', $profile) && trim((string) $profile['phone']) !== '') {
            $normalizedPhone = IoTeCService::normalizePhone((string) $profile['phone']);
            if (! IoTeCService::validatePhone($normalizedPhone)) {
                return response()->json([
                    'error' => 'Enter a valid Ugandan phone number, such as 0700 000 000 or +256700000000.',
                    'code' => 'INVALID_PHONE',
                ], 422);
            }
            $existingPhoneUser = $this->findUserByPhone($normalizedPhone);
            if ($existingPhoneUser && $existingPhoneUser->id !== $user->id) {
                return response()->json(['error' => 'That phone number is already linked to another account.', 'code' => 'PHONE_IN_USE'], 422);
            }
            $profile['phone'] = $normalizedPhone;
        }
        $user->update($profile);

        return response()->json([
            'message' => 'Profile updated successfully',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'auth_methods' => $this->authMethods($user),
                'avatar' => $user->avatar,
                'plan' => $user->plan,
                'planStatus' => $user->plan_status,
                'renewalDate' => $user->renewal_date?->format('Y-m-d'),
                'emailVerified' => (bool) $user->email_verified_at,
            ],
        ]);
    }

    /**
     * Delete user account
     */
    public function deleteAccount(Request $request)
    {
        $user = Auth::user();

        if (! $user) {
            return response()->json([
                'error' => 'Unauthorized',
            ], 401);
        }

        // Delete all user tokens
        app(AuthSessionService::class)->revokeAllSessions($user);

        // Delete user account
        $user->delete();

        return response()->json([
            'message' => 'Account deleted successfully',
        ]);
    }

    /**
     * Logout user
     */
    public function logout(Request $request)
    {
        $this->authSessions->revokeCurrentSession($request->user());

        return response()->json([
            'message' => 'Logged out successfully',
        ]);
    }

    public function changePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => 'nullable|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $user = $request->user();
        if ($user->password_set_at && (! isset($validated['current_password']) || ! Hash::check($validated['current_password'], $user->password))) {
            return response()->json([
                'error' => 'The current password is incorrect.',
                'code' => 'CURRENT_PASSWORD_INVALID',
            ], 422);
        }

        $user->forceFill(['password' => Hash::make($validated['password']), 'password_set_at' => now()])->save();
        // A password change is a security boundary: revoke every device and
        // require a fresh sign-in everywhere.
        app(AuthSessionService::class)->revokeAllSessions($user);

        return response()->json(['message' => 'Password changed successfully.']);
    }

    /**
     * Redirect to Google OAuth (web flow)
     */
    public function redirectToGoogle()
    {
        return Socialite::driver('google')->stateless()->redirect();
    }

    /**
     * Handle Google OAuth callback (web flow)
     */
    public function handleGoogleCallback(Request $request)
    {
        try {
            $googleUser = Socialite::driver('google')->stateless()->user();

            // Reuse shared handler for Google auth
            [$user, $isNewUser] = $this->findOrCreateUserFromGoogleUser($googleUser, $request);
            app(PartnerAttributionService::class)->attributeFromRequest($user, $request, 'login_recovery');

            // Finish in the browser so its installation ID is bound before
            // issuing credentials. The URL carries only a short-lived one-use proof.
            $proof = Str::random(80);
            WebBridgeToken::create([
                'user_id' => $user->id, 'token_hash' => hash('sha256', $proof),
                'next_path' => '/dashboard', 'expires_at' => now()->addMinutes(2),
                'issued_ip' => $request->ip(),
                'issued_user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
            ]);
            return redirect()->to($this->frontendUrls->url('/auth/callback', [
                'bridge_token' => $proof, 'new' => $isNewUser ? '1' : '0',
            ]))->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');

        } catch (HttpResponseException $e) {
            return redirect()->to($this->frontendUrls->url('/auth/callback', [
                'error' => 'account_access_unavailable',
            ]));
        } catch (\Exception $e) {
            \Log::error('Google OAuth error: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return redirect()->to($this->frontendUrls->url('/auth/callback', [
                'error' => 'authentication_failed',
            ]));
        }
    }

    /**
     * Get Google OAuth URL (for frontend web)
     */
    public function getGoogleAuthUrl()
    {
        $url = Socialite::driver('google')->stateless()->redirect()->getTargetUrl();

        return response()->json([
            'data' => [
                'url' => $url,
            ],
        ]);
    }

    /**
     * Request password reset
     */
    public function forgotPassword(Request $request)
    {
        $email = Str::lower(trim((string) $request->input('email')));
        $validator = Validator::make(['email' => $email], [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors(),
            ], 422);
        }

        $user = User::where('email', $email)->first();

        if (! $user) {
            // Don't reveal if user exists or not for security
            return response()->json([
                'message' => 'If an account exists with this email, a password reset link has been sent.',
            ]);
        }

        // Create password reset token
        $passwordReset = PasswordReset::createForEmail($email);

        // Send password reset email using EmailService
        $emailSent = EmailService::queue($email, 'password_reset', [
            'email' => $email,
            'token' => $passwordReset->token,
            'reset_url' => $this->frontendUrls->url('/reset-password', [
                'token' => $passwordReset->token,
                'email' => $user->email,
            ]),
        ]);

        if (! $emailSent) {
            return response()->json([
                'error' => 'Failed to send password reset email',
            ], 500);
        }

        return response()->json([
            'message' => 'If an account exists with this email, a password reset link has been sent.',
        ]);
    }

    /**
     * Reset password with token
     */
    public function resetPassword(Request $request)
    {
        $email = Str::lower(trim((string) $request->input('email')));
        $validator = Validator::make(array_merge($request->all(), ['email' => $email]), [
            'email' => 'required|email',
            'token' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors(),
            ], 422);
        }

        $passwordReset = PasswordReset::findByToken($request->token);

        if (! $passwordReset || ! $passwordReset->isValid() || $passwordReset->email !== $email) {
            return response()->json([
                'error' => 'Invalid or expired reset token',
            ], 422);
        }

        $user = User::where('email', $email)->first();

        if (! $user) {
            return response()->json([
                'error' => 'User not found',
            ], 404);
        }

        // Update password
        $user->update([
            'password' => Hash::make($request->password),
            'password_set_at' => now(),
        ]);

        // Mark token as used
        $passwordReset->update(['used' => true]);

        // Invalidate all existing tokens for this user
        app(AuthSessionService::class)->revokeAllSessions($user);

        return response()->json([
            'message' => 'Password reset successful. Please login with your new password.',
        ]);
    }

    /**
     * Handle mobile Google login/register using an access token.
     */
    public function googleMobile(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'access_token' => 'required|string',
            'partner_referral_code' => 'nullable|string|max:64',
            'partner_campaign' => 'nullable|string|max:128',
            'discovery_source' => 'nullable|string|max:64',
            'partner_click_id' => 'nullable|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors(),
            ], 422);
        }

        $failureStage = 'provider_exchange';

        try {
            $googleUser = Socialite::driver('google')->stateless()->userFromToken($request->input('access_token'));

            $failureStage = 'account_resolution';
            [$user, $isNewUser] = $this->findOrCreateUserFromGoogleUser($googleUser, $request, $failureStage);
            $failureStage = 'partner_attribution';
            app(PartnerAttributionService::class)->attributeFromRequest(
                $user,
                $request,
                $isNewUser ? $this->partnerAttributionMethod($request) : 'login_recovery'
            );

            $failureStage = 'session_creation';
            $token = $this->authSessions->issue($user, 'app');

            return response()->json([
                'message' => 'Login successful via Google',
                'data' => $this->buildAuthPayload($user, $token, 'google', $isNewUser, false),
            ]);
        } catch (HttpResponseException $e) {
            $response = $e->getResponse();
            if ($response instanceof \Illuminate\Http\JsonResponse) {
                $payload = $response->getData(true);
                if (is_array($payload) && ! isset($payload['code'])) {
                    $payload['code'] = $this->googleMobileFailureCode($failureStage);
                    $response->setData($payload);
                }
            }

            return $response;
        } catch (\Exception $e) {
            \Log::error('Google mobile OAuth error', [
                'stage' => $failureStage,
                'exception' => class_basename($e),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'error' => 'Failed to authenticate with Google',
                'code' => $this->googleMobileFailureCode($failureStage),
            ], 500);
        }
    }

    private function googleMobileFailureCode(string $stage): string
    {
        return match ($stage) {
            'provider_exchange' => 'GOOGLE_PROVIDER_FAILED',
            'account_lookup' => 'GOOGLE_ACCOUNT_LOOKUP_FAILED',
            'account_creation' => 'GOOGLE_ACCOUNT_CREATION_FAILED',
            'account_link' => 'GOOGLE_ACCOUNT_LINK_FAILED',
            'session_creation' => 'GOOGLE_SESSION_CREATION_FAILED',
            'partner_attribution' => 'GOOGLE_ATTRIBUTION_FAILED',
            default => 'GOOGLE_AUTH_FAILED',
        };
    }

    /**
     * Request phone login OTP (skipped when verification codes are disabled — MVP).
     */
    public function requestPhoneOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors(),
            ], 422);
        }

        if (! $this->verificationCodesRequired()) {
            return response()->json([
                'message' => 'OK',
            ]);
        }

        $phone = $request->input('phone');

        $otp = PhoneVerificationCode::createForPhone($phone);

        $sent = SmsService::sendOtp($phone, $otp->code);

        if (! $sent) {
            return response()->json([
                'error' => 'Failed to send OTP',
            ], 500);
        }

        return response()->json([
            'message' => 'OTP sent successfully',
        ]);
    }

    /**
     * Resolve user for phone sign-in: match by phone or email, or create with a placeholder email if needed.
     *
     * @return array{0: User, 1: bool}
     */
    protected function findOrCreateUserForPhoneAuth(string $phone, Request $request): array
    {
        $user = User::where('phone', $phone)->first();
        if ($user) {
            return [$user, false];
        }

        if ($request->filled('email')) {
            $user = User::where('email', $request->input('email'))->first();
            if ($user) {
                if (! $user->phone) {
                    $user->update(['phone' => $phone]);
                }

                return [$user, false];
            }
        }

        $customerRole = Role::where('name', 'customer')->first();
        if (! $customerRole) {
            throw new \RuntimeException('Customer role not found');
        }

        $email = $request->input('email');
        if (! $email) {
            $digits = preg_replace('/\D/', '', $phone) ?: 'x';
            $email = 'phone_'.$digits.'@phone-auth.local';
            $suffix = 0;
            while (User::where('email', $email)->exists()) {
                $suffix++;
                $email = 'phone_'.$digits.'_'.$suffix.'@phone-auth.local';
            }
        }

        $name = $request->input('name');
        if (! $name) {
            $digits = preg_replace('/\D/', '', $phone);
            $tail = strlen($digits) >= 4 ? substr($digits, -4) : ($digits ?: 'user');
            $name = 'User '.$tail;
        }

        $mvp = ! $this->verificationCodesRequired();

        if ($response = $this->registrationSecurity->registration($request, array_filter([
            'DISPLAY_NAME' => $name,
            'EMAIL' => $email,
            'PHONE' => $phone,
        ]))) {
            throw new HttpResponseException($response);
        }

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make(uniqid('phone_', true)),
            'phone' => $phone,
            'role_id' => $customerRole->id,
            'plan' => 'FREE',
            'plan_status' => 'NONE',
            'email_verified_at' => $mvp ? now() : ($request->filled('email') ? now() : null),
        ]);
        $this->registrationSecurity->stampNewUser($user, $request, 'PHONE_REGISTRATION');

        return [$user, true];
    }

    /**
     * Verify phone OTP and login/register user (OTP optional when verification codes are disabled — MVP).
     */
    public function verifyPhoneOtp(Request $request)
    {
        $requireOtp = $this->verificationCodesRequired();

        $validator = Validator::make($request->all(), [
            'phone' => 'required|string|max:255',
            'code' => $requireOtp ? 'required|string|size:6' : 'nullable|string|max:6',
            'name' => 'sometimes|string|max:255',
            'email' => 'sometimes|nullable|email|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors(),
            ], 422);
        }

        $phone = $request->input('phone');

        if ($requireOtp) {
            $code = $request->input('code');
            $record = PhoneVerificationCode::where('phone', $phone)
                ->where('code', $code)
                ->where('used', false)
                ->latest()
                ->first();

            if (! $record || ! $record->isValid()) {
                if ($record) {
                    $record->increment('attempts');
                }

                return response()->json([
                    'error' => 'Invalid or expired OTP code',
                ], 422);
            }

            $record->update(['used' => true]);
        }

        try {
            [$user, $isNewUser] = $this->findOrCreateUserForPhoneAuth($phone, $request);
            if (! $isNewUser && $response = $this->registrationSecurity->login($request, $user, array_filter([
                'DISPLAY_NAME' => $user->name,
                'EMAIL' => $user->email,
                'PHONE' => $user->phone,
            ]))) {
                return $response;
            }
            app(PartnerAttributionService::class)->attributeFromRequest(
                $user,
                $request,
                $isNewUser ? $this->partnerAttributionMethod($request) : 'login_recovery'
            );
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (\RuntimeException $e) {
            return response()->json([
                'error' => $e->getMessage(),
            ], 500);
        }

        if ($isNewUser && $user->email && ! str_ends_with(strtolower($user->email), '@phone-auth.local')) {
            try {
                EmailService::sendWelcome($user->email, $user->name);
            } catch (\Throwable $e) {
                \Log::warning('Welcome email failed after phone register: '.$e->getMessage());
            }
        }

        $token = $this->authSessions->issue($user, 'app');

        return response()->json([
            'message' => 'Login successful via phone',
            'data' => $this->buildAuthPayload($user, $token, 'phone', $isNewUser, false),
        ]);
    }

    /**
     * Handle Apple login/register (mobile).
     *
     * Accepts either a verified Apple `identity_token` or the legacy
     * `apple_user_id` value used by earlier mobile builds.
     */
    public function appleMobile(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'identity_token' => 'sometimes|nullable|string',
            'apple_user_id' => 'required_without:identity_token|nullable|string',
            'authorization_code' => 'sometimes|nullable|string',
            'email' => 'sometimes|nullable|email|max:255',
            'name' => 'sometimes|nullable|string|max:255',
            'first_name' => 'sometimes|nullable|string|max:255',
            'last_name' => 'sometimes|nullable|string|max:255',
            'full_name' => 'sometimes|nullable|array',
            'partner_referral_code' => 'nullable|string|max:64',
            'partner_campaign' => 'nullable|string|max:128',
            'discovery_source' => 'nullable|string|max:64',
            'partner_click_id' => 'nullable|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors(),
            ], 422);
        }

        $appleClaims = [];
        if ($request->filled('identity_token')) {
            try {
                $appleClaims = $this->verifyAppleIdentityToken($request->input('identity_token'));
            } catch (\Throwable $e) {
                $status = str_contains($e->getMessage(), 'not configured') ? 500 : 422;

                return response()->json([
                    'error' => $status === 500 ? 'Apple sign-in is not configured' : 'Invalid Apple identity token',
                    'message' => $e->getMessage(),
                ], $status);
            }
        }

        $appleUserId = $appleClaims['sub'] ?? $request->input('apple_user_id');
        $email = $request->input('email') ?: ($appleClaims['email'] ?? null);
        $email = is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)
            ? strtolower(trim($email))
            : null;
        $name = $this->resolveAppleDisplayName($request, $email, $appleUserId);

        // Try to find existing social account first
        $social = SocialAccount::where('provider', 'apple')
            ->where('provider_user_id', $appleUserId)
            ->first();

        $isNewUser = false;
        $user = $social?->user;

        if (! $user && $email) {
            $user = User::where('email', $email)->first();
        }

        $appleIdentities = array_filter([
            'DISPLAY_NAME' => $name,
            'EMAIL' => $email,
            'APPLE_SUB' => $appleUserId,
        ]);
        $appleSecurityResponse = $user
            ? $this->registrationSecurity->login($request, $user, $appleIdentities)
            : $this->registrationSecurity->registration($request, $appleIdentities);
        if ($appleSecurityResponse) {
            return $appleSecurityResponse;
        }

        if ($user && $email) {
            if ($this->isApplePlaceholderEmail($user->email) && ! User::where('email', $email)->whereKeyNot($user->id)->exists()) {
                $user->email = $email;
            }

            if (! $user->email_verified_at) {
                $user->email_verified_at = now();
            }

            if ($user->isDirty()) {
                $user->save();
            }
        }

        if (! $user) {
            $customerRole = Role::where('name', 'customer')->first();
            if (! $customerRole) {
                return response()->json([
                    'error' => 'Customer role not found',
                ], 500);
            }

            $user = User::create([
                'name' => $name,
                'email' => $email ?: $this->fallbackAppleEmail($appleUserId),
                'password' => Hash::make(uniqid('apple_', true)),
                'role_id' => $customerRole->id,
                'plan' => 'FREE',
                'plan_status' => 'NONE',
                'email_verified_at' => $email ? now() : null,
            ]);

            $isNewUser = true;
            $this->registrationSecurity->stampNewUser($user, $request, 'APPLE_REGISTRATION');
            if ($email) {
                EmailService::sendWelcome($user->email, $user->name);
            }
        }

        // Ensure social account exists/updated
        SocialAccount::updateOrCreate(
            [
                'provider' => 'apple',
                'provider_user_id' => $appleUserId,
            ],
            [
                'user_id' => $user->id,
                'email' => $email ?: $social?->email,
                'raw_profile' => $appleClaims ?: $social?->raw_profile,
                'last_login_at' => now(),
            ]
        );

        app(PartnerAttributionService::class)->attributeFromRequest(
            $user,
            $request,
            $isNewUser ? $this->partnerAttributionMethod($request) : 'login_recovery'
        );

        $token = $this->authSessions->issue($user, 'app');

        return response()->json([
            'message' => 'Login successful via Apple',
            'data' => $this->buildAuthPayload($user, $token, 'apple', $isNewUser, false),
        ]);
    }

    protected function partnerAttributionMethod(Request $request): string
    {
        return $request->input('discovery_source') === 'partner_selection'
            ? 'registration_selection'
            : 'referral_link';
    }

    protected function verifyAppleIdentityToken(string $identityToken): array
    {
        $keys = Cache::remember('apple_sign_in_jwks', now()->addHours(12), function () {
            $response = Http::acceptJson()
                ->timeout(5)
                ->get('https://appleid.apple.com/auth/keys');

            if (! $response->successful()) {
                throw new \RuntimeException('Could not fetch Apple public keys.');
            }

            return $response->json();
        });

        try {
            $decoded = JWT::decode($identityToken, JWK::parseKeySet($keys));
        } catch (\Throwable $e) {
            Cache::forget('apple_sign_in_jwks');
            throw new \RuntimeException('Apple token signature could not be verified.');
        }

        $claims = json_decode(json_encode($decoded), true) ?: [];

        if (($claims['iss'] ?? null) !== 'https://appleid.apple.com') {
            throw new \RuntimeException('Apple token issuer is invalid.');
        }

        if (empty($claims['sub'])) {
            throw new \RuntimeException('Apple token subject is missing.');
        }

        $configuredAudiences = array_values(array_filter((array) config('services.apple.client_ids', [])));
        if (empty($configuredAudiences)) {
            throw new \RuntimeException('Apple client id is not configured.');
        }

        $tokenAudiences = (array) ($claims['aud'] ?? []);
        if (empty(array_intersect($configuredAudiences, $tokenAudiences))) {
            throw new \RuntimeException('Apple token audience is invalid.');
        }

        return $claims;
    }

    protected function resolveAppleDisplayName(Request $request, ?string $email, string $appleUserId): string
    {
        $name = trim((string) $request->input('name', ''));
        if ($name !== '') {
            return $name;
        }

        $firstName = trim((string) ($request->input('first_name') ?: $request->input('full_name.givenName') ?: $request->input('full_name.given_name')));
        $lastName = trim((string) ($request->input('last_name') ?: $request->input('full_name.familyName') ?: $request->input('full_name.family_name')));
        $name = trim($firstName.' '.$lastName);

        if ($name !== '') {
            return $name;
        }

        return $email ? Str::before($email, '@') : 'Apple User '.substr(hash('sha256', $appleUserId), 0, 8);
    }

    protected function fallbackAppleEmail(string $appleUserId): string
    {
        return 'apple_'.substr(hash('sha256', $appleUserId), 0, 40).'@apple-auth.local';
    }

    protected function isApplePlaceholderEmail(?string $email): bool
    {
        return is_string($email) && str_ends_with($email, '@apple-auth.local');
    }

    /**
     * Shared helper: find or create a user from a Google Socialite user.
     *
     * @return array{0: User, 1: bool} [user, isNewUser]
     */
    protected function findOrCreateUserFromGoogleUser($googleUser, Request $request, ?string &$failureStage = null): array
    {
        $isNewUser = false;

        $email = $googleUser->getEmail();
        $googleId = $googleUser->getId();

        $failureStage = 'account_lookup';
        $social = null;
        if ($googleId) {
            $social = SocialAccount::where('provider', 'google')
                ->where('provider_user_id', $googleId)
                ->first();
        }

        $user = $social?->user;

        if (! $user && $email) {
            $user = User::whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower(trim($email))])->first();
        }

        $identities = array_filter([
            'DISPLAY_NAME' => $googleUser->getName(),
            'EMAIL' => $email,
            'GOOGLE_SUB' => $googleId,
        ]);
        $failureStage = $user ? 'account_lookup' : 'account_creation';
        $securityResponse = $user
            ? $this->registrationSecurity->login($request, $user, $identities)
            : $this->registrationSecurity->registration($request, $identities, true);
        if ($securityResponse) {
            throw new HttpResponseException($securityResponse);
        }

        if ($user) {
            // Update avatar if available
            if ($googleUser->getAvatar() && ! $user->avatar) {
                $user->update(['avatar' => $googleUser->getAvatar()]);
            }
            // Verify email for Google OAuth users (Google emails are pre-verified)
            if (! $user->email_verified_at) {
                $user->update(['email_verified_at' => now()]);
            }
        } else {
            $customerRole = Role::where('name', 'customer')->first();
            if (! $customerRole) {
                abort(500, 'Customer role not found');
            }

            $user = User::create([
                'name' => $googleUser->getName() ?: ($email ?: 'Google User'),
                'email' => $email,
                'password' => Hash::make(uniqid('google_', true)),
                'avatar' => $googleUser->getAvatar(),
                'role_id' => $customerRole->id,
                'plan' => 'FREE',
                'plan_status' => 'NONE',
                'email_verified_at' => $email ? now() : null,
            ]);

            $isNewUser = true;
            $this->registrationSecurity->stampNewUser($user, $request, 'GOOGLE_REGISTRATION');

            if ($user->email) {
                EmailService::sendWelcome($user->email, $user->name);
            }
        }

        if ($googleId) {
            $failureStage = 'account_link';
            SocialAccount::updateOrCreate(
                [
                    'provider' => 'google',
                    'provider_user_id' => $googleId,
                ],
                [
                    'user_id' => $user->id,
                    'email' => $email,
                    'raw_profile' => $googleUser->user ?? null,
                    'last_login_at' => now(),
                ]
            );
        }

        return [$user, $isNewUser];
    }

    /**
     * Issue one-time bridge token so browser can bootstrap authenticated web session.
     */
    public function issueWebBridgeToken(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'next_path' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors(),
            ], 422);
        }

        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $nextPath = $this->normalizeBridgeNextPath($request->input('next_path'));
        $plainToken = Str::random(80);
        $tokenHash = hash('sha256', $plainToken);
        $ttlMinutes = max((int) config('api.web_bridge_ttl_minutes', 2), 1);

        WebBridgeToken::create([
            'user_id' => $user->id,
            'token_hash' => $tokenHash,
            'next_path' => $nextPath,
            'expires_at' => now()->addMinutes($ttlMinutes),
            'issued_ip' => $request->ip(),
            'issued_user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
        ]);

        return response()->json([
            'message' => 'Web bridge token issued',
            'data' => [
                'bridge_token' => $plainToken,
                'next_path' => $nextPath,
                'expires_at' => now()->addMinutes($ttlMinutes)->toIso8601String(),
            ],
        ]);
    }

    /**
     * Consume one-time bridge token and return auth payload for web app.
     */
    public function consumeWebBridgeToken(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'bridge_token' => 'required|string|min:40|max:255',
            'next_path' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors(),
            ], 422);
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($request) {
        $tokenHash = hash('sha256', (string) $request->input('bridge_token'));
        $bridge = WebBridgeToken::query()->lockForUpdate()
            ->where('token_hash', $tokenHash)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();

        if (! $bridge) {
            return response()->json([
                'error' => 'Bridge token is invalid or expired.',
            ], 422);
        }

        $user = User::find($bridge->user_id);
        if (! $user) {
            $bridge->update([
                'used_at' => now(),
                'consumed_ip' => $request->ip(),
                'consumed_user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
            ]);

            return response()->json([
                'error' => 'Account not found for this token.',
            ], 404);
        }

        if ($response = $this->accountSecurity->blockingResponse($user)) {
            $bridge->update([
                'used_at' => now(),
                'consumed_ip' => $request->ip(),
                'consumed_user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
            ]);

            return $response;
        }

        $bridge->update([
            'used_at' => now(),
            'consumed_ip' => $request->ip(),
            'consumed_user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
        ]);

        $token = $this->authSessions->issue($user, 'web');
        $nextPath = $this->normalizeBridgeNextPath($request->input('next_path') ?: $bridge->next_path);

        return response()->json([
            'message' => 'Bridge token consumed',
            'data' => array_merge(
                $this->buildAuthPayload($user, $token, 'web_bridge', false, false),
                ['next_path' => $nextPath]
            ),
        ])->header('Cache-Control', 'no-store');
        }, 3);
    }
}
