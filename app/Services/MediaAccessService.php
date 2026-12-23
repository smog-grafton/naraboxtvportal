<?php

namespace App\Services;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\TVShow;
use App\Models\User;
use App\Models\UserPurchase;
use App\Models\UserRental;
use App\Models\UserSubscription;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class MediaAccessService
{
    public function __construct(
        private readonly PendingPaymentResolverService $pendingPaymentResolver,
        private readonly PartnerBenefitService $partnerBenefits,
    ) {}

    public function resolveMedia(Model $content): Movie|TVShow|null
    {
        if ($content instanceof Movie || $content instanceof TVShow) {
            return $content;
        }

        if (! $content instanceof Episode) {
            return null;
        }

        $content->loadMissing('season.tvShow', 'season.media');

        return $content->season?->tvShow ?? $content->season?->media;
    }

    /**
     * The single entitlement decision used by playback, access checks, and downloads.
     *
     * @return array<string, mixed>
     */
    public function evaluate(Movie|TVShow $media, ?User $user, bool $allowPartnerBenefits = true): array
    {
        $decision = $this->evaluateDecision($media, $user, $allowPartnerBenefits);

        // This stays at debug level in normal production logging, but gives
        // support an exact, sanitized explanation when entitlement tracing is
        // enabled. Do not put titles, email addresses, tokens, or phone data
        // in this event.
        $this->emitDecisionTrace($media, $user, $decision);

        return $decision;
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluateDecision(Movie|TVShow $media, ?User $user, bool $allowPartnerBenefits): array
    {
        $canRent = ! empty($media->price_rent);
        $canBuy = ! empty($media->price_buy);
        $pricing = [
            'can_rent' => $canRent,
            'can_buy' => $canBuy,
            'rent_price' => $media->price_rent,
            'buy_price' => $media->price_buy,
        ];

        if ($configurationError = $this->configurationError($media)) {
            return $this->configurationDenial($configurationError, $pricing);
        }

        if (! (bool) $media->is_free && ! (bool) $media->is_premium && ! $canRent && ! $canBuy) {
            return $this->configurationDenial(
                'This title does not have a valid access configuration.',
                $pricing,
            );
        }

        if ((bool) $media->is_free) {
            return [
                'has_access' => true,
                'access_type' => 'FREE',
                'reason' => 'Content is free',
                'code' => 'ACCESS_GRANTED',
                'http_status' => 200,
            ];
        }

        if (! $user) {
            return array_merge([
                'has_access' => false,
                'access_type' => null,
                'reason' => 'Sign in to access this title.',
                'message' => 'Sign in again, then request the download from the title page.',
                'code' => 'AUTHENTICATION_REQUIRED',
                'requires_auth' => true,
                'http_status' => 401,
            ], $pricing);
        }

        $modelType = $media::class;

        $purchase = UserPurchase::query()
            ->where('user_id', $user->id)
            ->where('purchasable_type', $modelType)
            ->where('purchasable_id', $media->id)
            ->first();

        if ($purchase) {
            return [
                'has_access' => true,
                'access_type' => 'PURCHASED',
                'reason' => 'You own this content',
                'code' => 'ACCESS_GRANTED',
                'purchased_at' => $purchase->purchased_at?->toIso8601String(),
                'http_status' => 200,
            ];
        }

        $rental = UserRental::query()
            ->where('user_id', $user->id)
            ->where('rentable_type', $modelType)
            ->where('rentable_id', $media->id)
            ->where('is_active', true)
            ->where('expires_at', '>', now())
            ->first();

        if ($rental) {
            return [
                'has_access' => true,
                'access_type' => 'RENTED',
                'reason' => 'You have rented this content',
                'code' => 'ACCESS_GRANTED',
                'expires_at' => $rental->expires_at?->toIso8601String(),
                'days_remaining' => now()->diffInDays($rental->expires_at, false),
                'http_status' => 200,
            ];
        }

        $partnerMovieOffer = $allowPartnerBenefits && $media instanceof Movie
            ? $this->partnerBenefits->firstMovieOffer($user, $media)
            : null;
        if ($partnerMovieOffer['claimed'] ?? false) {
            return [
                'has_access' => true,
                'access_type' => 'PARTNER_BENEFIT',
                'reason' => $partnerMovieOffer['message'],
                'code' => 'ACCESS_GRANTED',
                'partner_benefit_offer' => $partnerMovieOffer,
                'http_status' => 200,
            ];
        }

        $pendingTransaction = $this->pendingPaymentResolver->getPendingContentTransaction(
            $user->id,
            $modelType,
            $media->id,
        );

        if ($pendingTransaction) {
            $isManualReview = $pendingTransaction->paymentGateway?->type === 'MANUAL';

            return array_merge([
                'has_access' => false,
                'access_type' => 'PENDING',
                'reason' => $isManualReview
                    ? 'Payment is waiting for admin approval.'
                    : 'We are still confirming your payment.',
                'code' => 'PAYMENT_PENDING',
                'pending_payment' => true,
                'transaction_ref' => $pendingTransaction->transaction_ref,
                'payment_state' => app(PaymentLifecycleService::class)->effectiveLocalStatus($pendingTransaction),
                'can_retry' => false,
                'requires_payment' => true,
                'http_status' => 403,
            ], $pricing);
        }

        if ((bool) $media->is_premium) {
            $subscriptionEntitlement = $this->subscriptionEntitlement($user);
            $configuredPlanIds = $this->configuredSubscriptionPlanIds($media);

            if ($subscriptionEntitlement) {
                if ($configuredPlanIds !== [] && ! in_array($subscriptionEntitlement['plan_id'], $configuredPlanIds, true)) {
                    return array_merge([
                        'has_access' => false,
                        'access_type' => 'PREMIUM',
                        'reason' => 'Your active subscription does not include this title.',
                        'code' => 'PLAN_NOT_ELIGIBLE',
                        'requires_subscription' => true,
                        'http_status' => 403,
                    ], $pricing);
                }

                return [
                    'has_access' => true,
                    'access_type' => 'SUBSCRIPTION',
                    'reason' => 'You have an active subscription',
                    'code' => 'ACCESS_GRANTED',
                    'subscription_expires_at' => $subscriptionEntitlement['expires_at'],
                    'http_status' => 200,
                ];
            }

            $pendingSubscription = $this->pendingPaymentResolver
                ->getPendingSubscriptionTransaction($user->id);

            if ($pendingSubscription) {
                $isManualReview = $pendingSubscription->paymentGateway?->type === 'MANUAL';

                return array_merge([
                    'has_access' => false,
                    'access_type' => 'PENDING',
                    'reason' => $isManualReview
                        ? 'Your subscription payment is waiting for admin approval.'
                        : 'We are still confirming your subscription payment.',
                    'code' => 'PAYMENT_PENDING',
                    'pending_payment' => true,
                    'transaction_ref' => $pendingSubscription->transaction_ref,
                    'payment_state' => app(PaymentLifecycleService::class)->effectiveLocalStatus($pendingSubscription),
                    'can_retry' => false,
                    'requires_subscription' => true,
                    'http_status' => 403,
                ], $pricing);
            }

            if ($partnerMovieOffer) {
                return $this->partnerMovieOfferResult($partnerMovieOffer, $pricing);
            }

            $hadExpiredSubscription = UserSubscription::query()
                ->where('user_id', $user->id)
                ->where(function ($query) {
                    $query->where('expires_at', '<=', now())
                        ->orWhereIn('status', ['EXPIRED', 'CANCELLED']);
                })
                ->exists();

            if (! $hadExpiredSubscription) {
                $hadExpiredSubscription = Subscription::query()
                    ->where('user_id', $user->id)
                    ->where(function ($query) {
                        $query->whereIn('status', ['EXPIRED', 'CANCELLED'])
                            ->orWhere('end_date', '<=', now());
                    })
                    ->exists();
            }

            return array_merge([
                'has_access' => false,
                'access_type' => 'PREMIUM',
                'reason' => $hadExpiredSubscription
                    ? 'Your subscription has expired. Renew it to continue.'
                    : 'This title requires an active subscription.',
                'code' => $hadExpiredSubscription ? 'ENTITLEMENT_EXPIRED' : 'SUBSCRIPTION_REQUIRED',
                'requires_subscription' => true,
                'http_status' => 403,
            ], $pricing);
        }

        $hadExpiredRental = UserRental::query()
            ->where('user_id', $user->id)
            ->where('rentable_type', $modelType)
            ->where('rentable_id', $media->id)
            ->where('expires_at', '<=', now())
            ->exists();

        if ($partnerMovieOffer) {
            return $this->partnerMovieOfferResult($partnerMovieOffer, $pricing);
        }

        if ($hadExpiredRental) {
            return array_merge([
                'has_access' => false,
                'access_type' => 'PAID',
                'reason' => 'Your rental has expired. Rent or buy this title to continue.',
                'code' => 'ENTITLEMENT_EXPIRED',
                'requires_payment' => true,
                'http_status' => 403,
            ], $pricing);
        }

        $code = match (true) {
            $canRent && $canBuy => 'ENTITLEMENT_REQUIRED',
            $canRent => 'RENTAL_REQUIRED',
            $canBuy => 'PURCHASE_REQUIRED',
            default => 'ENTITLEMENT_CONFIGURATION_ERROR',
        };

        return array_merge([
            'has_access' => false,
            'access_type' => $canRent || $canBuy ? 'PAID' : 'UNKNOWN',
            'reason' => $canRent || $canBuy
                ? 'Rent or buy this title to continue.'
                : 'Access to this title is unavailable.',
            'code' => $code,
            'requires_payment' => $canRent || $canBuy,
            'http_status' => 403,
        ], $pricing);
    }

    /**
     * Resolve the subscription source used by the authoritative access
     * evaluator. Card snapshots consume this metadata only; they never become
     * a replacement for server-side playback authorization.
     *
     * A null plan ID deliberately means this is a valid legacy/manual grant
     * which cannot satisfy a title with an explicit modern plan mapping.
     *
     * @return array{source: 'MODERN'|'LEGACY'|'MANUAL', plan_id: ?int, expires_at: ?string}|null
     */
    public function subscriptionEntitlement(User $user): ?array
    {
        $resolved = app(SubscriptionEntitlementService::class)->resolve($user);
        if (! $resolved['has_active_subscription']) {
            return null;
        }
        return [
            'source' => $resolved['entitlement_source'],
            'plan_id' => $resolved['plan_id'],
            'expires_at' => $resolved['expires_at'],
            'started_at' => $resolved['started_at'],
            'is_shared' => $resolved['is_shared'],
        ];
    }

    private function partnerMovieOfferResult(array $offer, array $pricing): array
    {
        return array_merge([
            'has_access' => false,
            'access_type' => 'PARTNER_OFFER',
            'reason' => $offer['message'],
            'code' => 'PARTNER_FIRST_MOVIE_FREE_AVAILABLE',
            'requires_claim' => true,
            'partner_benefit_offer' => $offer,
            'http_status' => 403,
        ], $pricing);
    }

    /**
     * A creator setting is the only intentional content-to-plan mapping. A
     * title without one remains available to every valid subscription, which
     * preserves the platform catalogue's historic subscription behaviour.
     *
     * @return list<int>
     */
    private function configuredSubscriptionPlanIds(Movie|TVShow $media): array
    {
        $media->loadMissing('monetizationSetting');
        $setting = $media->getRelation('monetizationSetting');

        if (! $setting || ! $setting->subscription_enabled || $setting->status !== 'approved') {
            return [];
        }

        return array_values(array_unique(array_map(
            'intval',
            is_array($setting->subscription_plan_ids) ? $setting->subscription_plan_ids : [],
        )));
    }

    private function configurationError(Movie|TVShow $media): ?string
    {
        if ((bool) $media->is_free && (bool) $media->is_premium) {
            return 'This title is marked as both free and subscription-only.';
        }

        $media->loadMissing('monetizationSetting');
        $setting = $media->getRelation('monetizationSetting');
        if (! $setting) {
            return null;
        }

        if ((bool) $media->is_premium && ! $setting->subscription_enabled) {
            return 'This title is marked subscription-only, but its subscription entitlement is disabled.';
        }

        if (! (bool) $media->is_premium || ! $setting->subscription_enabled) {
            return null;
        }

        if ($setting->status !== 'approved') {
            return 'This title’s subscription entitlement has not been approved.';
        }

        $planIds = is_array($setting->subscription_plan_ids) ? $setting->subscription_plan_ids : [];
        if ($planIds === [] || count(array_filter($planIds, fn ($id) => filter_var($id, FILTER_VALIDATE_INT) !== false && (int) $id > 0)) !== count($planIds)) {
            return 'This title’s subscription plan eligibility is incomplete.';
        }

        $uniquePlanIds = array_values(array_unique(array_map('intval', $planIds)));
        if (SubscriptionPlan::query()->whereIn('id', $uniquePlanIds)->count() !== count($uniquePlanIds)) {
            return 'This title references a subscription plan that no longer exists.';
        }

        return null;
    }

    /**
     * @param array<string, mixed> $pricing
     * @return array<string, mixed>
     */
    private function configurationDenial(string $reason, array $pricing): array
    {
        return array_merge([
            'has_access' => false,
            'access_type' => 'CONFIGURATION_ERROR',
            'reason' => $reason,
            'code' => 'ENTITLEMENT_CONFIGURATION_ERROR',
            'http_status' => 409,
        ], $pricing);
    }

    /**
     * @param array<string, mixed> $decision
     */
    private function emitDecisionTrace(Movie|TVShow $media, ?User $user, array $decision): void
    {
        $subscription = $user ? app(DeviceAccessPolicy::class)->subscription($user) : null;
        $configuredPlanIds = $this->configuredSubscriptionPlanIds($media);
        $context = [
            'user_id' => $user?->id,
            'device_id' => request()?->header('X-NBX-Device-ID'),
            'content_type' => $media instanceof Movie ? 'MOVIE' : 'TV_SHOW',
            'content_id' => $media->id,
            'is_free' => (bool) $media->is_free,
            'is_premium' => (bool) $media->is_premium,
            'subscription_id' => $subscription?->id,
            'subscription_status' => $subscription?->status,
            'plan_id' => $subscription?->subscription_plan_id,
            'subscription_expiry_valid' => $subscription?->isActive(),
            'configured_plan_ids' => $configuredPlanIds,
            'plan_eligible' => $configuredPlanIds === []
                ? null
                : ($subscription ? in_array((int) $subscription->subscription_plan_id, $configuredPlanIds, true) : false),
            'purchase_found' => ($decision['access_type'] ?? null) === 'PURCHASED',
            'rental_found' => ($decision['access_type'] ?? null) === 'RENTED',
            'decision' => ($decision['has_access'] ?? false) ? 'ALLOW' : 'DENY',
            'reason' => $decision['code'] ?? 'ACCESS_DENIED',
        ];

        // Successful entitlement checks happen on playback, browsing, and
        // download authorization. Per-request traces are useful temporarily,
        // but must not fill the production log during normal traffic.
        if ((bool) config('services.media_access.log_decisions', false)) {
            Log::debug('entitlement.decision', $context);
        }

        if (($decision['code'] ?? null) === 'ENTITLEMENT_CONFIGURATION_ERROR') {
            Log::warning('entitlement.configuration_error', $context);
        }
    }
}
