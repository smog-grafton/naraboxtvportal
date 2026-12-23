<?php

namespace App\Http\Controllers\Api\Partner;

use App\Http\Controllers\Controller;
use App\Models\Partner;
use App\Models\PartnerAttribution;
use App\Models\PartnerBenefit;
use App\Models\PartnerBenefitType;
use App\Models\PartnerCampaign;
use App\Models\PartnerEarning;
use App\Models\PartnerReferralEvent;
use App\Services\FrontendUrlService;
use App\Services\PartnerAnalyticsService;
use App\Services\PartnerApplicationService;
use App\Services\PartnerAttributionService;
use App\Services\PartnerCommissionPolicy;
use App\Services\PartnerDiscoveryService;
use App\Services\PartnerWalletService;
use App\Services\WithdrawalPolicyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PartnerController extends Controller
{
    public function __construct(
        private readonly PartnerAttributionService $attributions,
        private readonly PartnerApplicationService $applications,
        private readonly PartnerAnalyticsService $analyticsService,
        private readonly PartnerDiscoveryService $discovery,
        private readonly PartnerWalletService $wallets,
        private readonly WithdrawalPolicyService $policy,
        private readonly FrontendUrlService $frontendUrls,
        private readonly PartnerCommissionPolicy $commissionPolicy,
    ) {}

    public function discovery(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:20'],
        ]);
        $queryText = trim((string) ($validated['q'] ?? ''));
        $limit = (int) ($validated['limit'] ?? 3);
        $partners = $this->discovery->discover($queryText, $limit)
            ->map(fn (Partner $partner): array => $this->formatDiscoveryPartner($partner));

        return response()->json(['data' => $partners]);
    }

    public function referralCodeAssistance(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:5'],
        ]);
        $result = $this->discovery->assistReferralCode(
            $validated['code'],
            (int) ($validated['limit'] ?? 3)
        );

        return response()->json(['data' => [
            'input' => $result['input'],
            'exact_match' => $result['exact_match']
                ? $this->formatDiscoveryPartner($result['exact_match'])
                : null,
            'suggestions' => $result['suggestions']
                ->map(fn (Partner $partner): array => $this->formatDiscoveryPartner($partner))
                ->values(),
        ]]);
    }

    public function resolve(string $code, Request $request): JsonResponse
    {
        $campaign = $request->query('campaign');
        [$partner, $campaignRecord] = $this->attributions->resolve($code, is_string($campaign) ? $campaign : null);
        if (! $partner || ! $partner->isActiveAt() || ($campaignRecord && ! $campaignRecord->isActiveAt())) {
            return response()->json(['success' => false, 'message' => 'Referral link not found.'], 404);
        }

        return response()->json(['success' => true, 'data' => [
            'partner' => [
                'display_name' => $partner->display_name,
                'slug' => $partner->slug,
                'referral_code' => $partner->referral_code,
                'profile_image' => $partner->profile_image,
                'profile_image_url' => $partner->profileImageUrl(),
                'bio' => $partner->bio,
            ],
            'offers' => $partner->benefits()->currentlyActive()
                ->whereHas('benefitType', fn ($query) => $query->where('globally_enabled', true))
                ->with('benefitType')->get()
                ->map(fn (PartnerBenefit $benefit): array => [
                    'code' => $benefit->benefitType->code,
                    'name' => $benefit->benefitType->name,
                    'percentage_bps' => data_get($benefit->resolvedConfiguration(), 'percentage_bps'),
                ])->values(),
            'campaign' => $campaignRecord ? [
                'name' => $campaignRecord->name,
                'slug' => $campaignRecord->slug,
                'referral_code' => $campaignRecord->referral_code,
            ] : null,
        ]]);
    }

    public function visit(string $code, Request $request): JsonResponse
    {
        $campaign = $request->input('campaign') ?? $request->query('campaign');
        $event = $this->attributions->recordVisit($request, $code, is_string($campaign) ? $campaign : null);

        return $event
            ? response()->json(['success' => true, 'data' => [
                'anonymous_click_id' => $event->anonymous_click_id,
                'expires_at' => $event->expires_at?->toIso8601String(),
            ]])
            : response()->json(['success' => false, 'message' => 'Referral link not found.'], 404);
    }

    public function attribute(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'partner_referral_code' => ['nullable', 'string', 'max:64'],
            'partner_campaign' => ['nullable', 'string', 'max:128'],
            'attribution_method' => ['nullable', 'string', 'max:32'],
            'discovery_source' => ['nullable', 'string', 'max:64'],
            'partner_click_id' => ['nullable', 'uuid'],
        ]);
        $attribution = $this->attributions->attributeFromRequest(
            $request->user(),
            $request,
            $validated['attribution_method'] ?? 'referral_link'
        );

        if (! $attribution) {
            return response()->json(['success' => false, 'message' => 'Referral could not be confirmed.'], 422);
        }

        return response()->json(['success' => true, 'data' => [
            'partner' => $attribution->partner->display_name,
            'attributed_at' => $attribution->attributed_at?->toIso8601String(),
        ]]);
    }

    public function application(Request $request): JsonResponse
    {
        $partner = $request->user()?->partnerProfile;

        return response()->json(['success' => true, 'data' => [
            'application' => $partner ? $this->formatPartner($partner) : null,
        ]]);
    }

    public function apply(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'display_name' => ['nullable', 'string', 'max:255'],
            'bio' => ['nullable', 'string', 'max:5000'],
            'partner_type' => ['nullable', 'string', 'max:60'],
            'audience_size' => ['nullable', 'string', 'max:60'],
            'channels' => ['nullable', 'array', 'max:12'],
            'channels.*' => ['string', 'max:60'],
            'location' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'plan' => ['nullable', 'string', 'max:2000'],
            'social_links' => ['nullable', 'array', 'max:8'],
            'social_links.*' => ['nullable', 'string', 'max:300'],
        ]);
        $partner = $this->applications->apply($request->user(), $validated);

        return response()->json(['success' => true, 'data' => [
            'application' => $this->formatPartner($partner),
        ]], $partner->wasRecentlyCreated ? 201 : 200);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $partner = $this->currentPartner($request);
        if (! $partner) {
            return $this->notPartner();
        }

        $earnings = PartnerEarning::query()->where('partner_id', $partner->id);
        $balance = $this->wallets->balances($partner->user);
        $metrics = $this->analyticsService->summary($partner);
        $activeBenefits = $partner->benefits()
            ->currentlyActive()
            ->whereHas('benefitType', fn ($query) => $query->where('globally_enabled', true))
            ->with('benefitType')
            ->withCount([
                'claims as usage_count' => fn ($query) => $query->where('status', 'redeemed'),
                'claims as conversion_count' => fn ($query) => $query
                    ->where('status', 'redeemed')
                    ->whereNotNull('transaction_id'),
            ])
            ->get()
            ->map(fn ($benefit): array => [
                'id' => $benefit->id,
                'code' => $benefit->benefitType->code,
                'name' => $benefit->benefitType->name,
                'description' => $benefit->benefitType->description,
                'configuration' => $benefit->resolvedConfiguration(),
                'usage_count' => (int) $benefit->usage_count,
                'conversion_count' => (int) $benefit->conversion_count,
                'starts_at' => $benefit->starts_at?->toIso8601String(),
                'ends_at' => $benefit->ends_at?->toIso8601String(),
            ]);

        return response()->json(['success' => true, 'data' => [
            'partner' => $this->formatPartner($partner),
            'commission' => $this->commissionPolicy->describe($partner),
            'metrics' => $metrics,
            'wallet' => $balance,
            'withdrawal_policy' => $this->policy->publicPolicy('partner'),
            'recent_earnings' => (clone $earnings)->with(['transaction.transactionable', 'campaign'])
                ->latest('earned_at')->limit(10)->get()->map(fn (PartnerEarning $earning) => $this->formatEarning($earning)),
            'referral_link' => $this->referralLink($partner),
            'active_benefits' => $activeBenefits,
        ]]);
    }

    public function analytics(Request $request): JsonResponse
    {
        $partner = $this->currentPartner($request);
        if (! $partner) {
            return $this->notPartner();
        }

        $rows = $this->analyticsService->daily($partner, (int) $request->query('days', 30));

        return response()->json(['success' => true, 'data' => ['days' => $rows]]);
    }

    public function referrals(Request $request): JsonResponse
    {
        $partner = $this->currentPartner($request);
        if (! $partner) {
            return $this->notPartner();
        }

        $paginator = PartnerAttribution::query()->where('partner_id', $partner->id)
            ->with(['campaign', 'user:id,created_at'])
            ->when($request->query('status') === 'paying', fn ($query) => $query->whereIn('user_id', $this->payingViewers($partner)))
            ->when($request->query('status') === 'waiting', fn ($query) => $query->whereNotIn('user_id', $this->payingViewers($partner)))
            ->latest('attributed_at')->paginate(min(50, max(1, (int) $request->query('per_page', 20))));
        $payingIds = $this->payingViewers($partner)->pluck('viewer_user_id')->flip();
        $items = $paginator->getCollection()->map(fn (PartnerAttribution $attribution) => [
            'viewer_ref' => 'viewer-'.substr(hash('sha256', $partner->id.':'.$attribution->user_id), 0, 10),
            'registered_at' => $attribution->attributed_at?->toIso8601String(),
            'commission_valid_until' => $attribution->commission_valid_until?->toIso8601String(),
            'paying' => $payingIds->has($attribution->user_id),
            'campaign' => $attribution->campaign?->name,
        ]);

        return response()->json(['success' => true, 'data' => [
            'referrals' => $items,
            'pagination' => $this->pagination($paginator),
        ]]);
    }

    public function transactions(Request $request): JsonResponse
    {
        $partner = $this->currentPartner($request);
        if (! $partner) {
            return $this->notPartner();
        }

        $paginator = PartnerEarning::query()->where('partner_id', $partner->id)
            ->with(['transaction.transactionable', 'campaign'])
            ->when(in_array($request->query('status'), ['pending', 'available', 'reversed'], true),
                fn ($query) => $query->where('status', $request->query('status')))
            ->latest('earned_at')->latest('id')
            ->paginate(min(50, max(1, (int) $request->query('per_page', 20))));

        return response()->json(['success' => true, 'data' => [
            'transactions' => $paginator->getCollection()->map(fn (PartnerEarning $earning) => $this->formatEarning($earning)),
            'pagination' => $this->pagination($paginator),
        ]]);
    }

    public function earnings(Request $request): JsonResponse
    {
        return $this->transactions($request);
    }

    public function profile(Request $request): JsonResponse
    {
        $partner = $this->currentPartner($request);
        if (! $partner) {
            return $this->notPartner();
        }

        return response()->json(['success' => true, 'data' => ['partner' => $this->formatPartner($partner)]]);
    }

    public function benefits(Request $request): JsonResponse
    {
        $partner = $this->currentPartner($request);
        if (! $partner) {
            return $this->notPartner();
        }

        $benefits = PartnerBenefitType::query()
            ->orderBy('name')
            ->get()
            ->map(function (PartnerBenefitType $type) use ($partner): array {
                $benefit = $partner->benefits()
                    ->withCount([
                        'claims as usage_count' => fn ($query) => $query->where('status', 'redeemed'),
                        'claims as conversion_count' => fn ($query) => $query
                            ->where('status', 'redeemed')
                            ->whereNotNull('transaction_id'),
                    ])
                    ->where('benefit_type_id', $type->id)
                    ->first();

                return $this->formatBenefitOption($type, $benefit);
            });

        return response()->json(['success' => true, 'data' => ['benefits' => $benefits]]);
    }

    public function updateBenefit(string $code, Request $request): JsonResponse
    {
        $partner = $this->currentPartner($request);
        if (! $partner) {
            return $this->notPartner();
        }

        $type = PartnerBenefitType::query()->where('code', strtoupper($code))->first();
        if (! $type) {
            return response()->json(['success' => false, 'message' => 'Audience benefit not found.'], 404);
        }

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'percentage_bps' => ['sometimes', 'integer', 'min:100', 'max:5000'],
        ]);

        if ($validated['enabled'] && ! $type->globally_enabled) {
            return response()->json([
                'success' => false,
                'message' => 'This audience benefit is not currently available from NaraBox.',
            ], 422);
        }

        $benefit = $partner->benefits()->firstOrNew(['benefit_type_id' => $type->id]);
        $configuration = $benefit->configuration ?? [];

        if ($type->code === PartnerBenefitType::FIRST_PAYMENT_DISCOUNT) {
            $percentageBps = (int) ($validated['percentage_bps']
                ?? $configuration['percentage_bps']
                ?? $type->default_configuration['percentage_bps']
                ?? 1000);
            $configuration['percentage_bps'] = max(100, min(5000, $percentageBps));
        }

        $benefit->fill([
            'enabled' => (bool) $validated['enabled'],
            'configuration' => $configuration,
        ])->save();

        $benefit->loadCount([
            'claims as usage_count' => fn ($query) => $query->where('status', 'redeemed'),
            'claims as conversion_count' => fn ($query) => $query
                ->where('status', 'redeemed')
                ->whereNotNull('transaction_id'),
        ]);

        return response()->json(['success' => true, 'data' => [
            'benefit' => $this->formatBenefitOption($type, $benefit),
        ]]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $partner = $this->currentPartner($request);
        if (! $partner) {
            return $this->notPartner();
        }

        $validated = $request->validate([
            'display_name' => ['sometimes', 'string', 'max:255'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'social_links' => ['sometimes', 'array', 'max:8'],
            'social_links.*' => ['nullable', 'string', 'max:300'],
            'profile_photo' => ['sometimes', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
        ]);
        $updates = collect($validated)->only(['display_name', 'bio', 'social_links'])->all();

        if ($request->hasFile('profile_photo')) {
            $path = $request->file('profile_photo')->store('partners/profile-images', 'public');
            if (! $path) {
                return response()->json(['success' => false, 'message' => 'The profile photo could not be stored.'], 500);
            }

            $previous = trim((string) $partner->profile_image);
            $updates['profile_image'] = $path;
            $partner->update($updates);
            if ($previous !== '' && ! filter_var($previous, FILTER_VALIDATE_URL) && ! str_starts_with($previous, '/storage/')) {
                Storage::disk('public')->delete($previous);
            }
        } elseif ($updates !== []) {
            $partner->update($updates);
        }

        return response()->json(['success' => true, 'data' => [
            'partner' => $this->formatPartner($partner->fresh()),
        ]]);
    }

    public function campaigns(Request $request): JsonResponse
    {
        $partner = $this->currentPartner($request);
        if (! $partner) {
            return $this->notPartner();
        }

        if ($request->isMethod('post')) {
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:120'],
                'slug' => ['nullable', 'string', 'max:80'],
            ]);
            $base = Str::limit(Str::slug($validated['slug'] ?? $validated['name']), 60, '') ?: 'campaign';
            $slug = $base;
            for ($suffix = 2; $partner->campaigns()->where('slug', $slug)->exists(); $suffix++) {
                $slug = $base.'-'.$suffix;
            }
            $codeBase = strtoupper(Str::limit($partner->slug.'-'.$slug, 58, ''));
            $code = $codeBase;
            for ($suffix = 2; PartnerCampaign::query()->where('referral_code', $code)->exists(); $suffix++) {
                $code = $codeBase.'-'.$suffix;
            }
            // A campaign pays the partner's own rate. Only an admin can give it
            // a different one.
            $campaign = $partner->campaigns()->create([
                'name' => $validated['name'],
                'slug' => $slug,
                'referral_code' => $code,
                'status' => 'active',
            ]);

            return response()->json(['success' => true, 'data' => [
                'campaign' => $this->formatCampaign($partner, $campaign),
            ]], 201);
        }

        $campaigns = $partner->campaigns()->latest()
            ->withCount([
                'attributions as registrations',
                'referralEvents as visits' => fn ($query) => $query->where('event_type', 'visit'),
            ])->get();
        $earned = $partner->earnings()->whereNotNull('campaign_id')->whereNotIn('status', ['reversed'])
            ->selectRaw('campaign_id, COUNT(*) AS payments, SUM(partner_amount_minor) AS commission')
            ->groupBy('campaign_id')->get()->keyBy('campaign_id');

        return response()->json(['success' => true, 'data' => [
            'campaigns' => $campaigns->map(fn (PartnerCampaign $campaign): array => $this->formatCampaign(
                $partner, $campaign, $earned->get($campaign->id)
            )),
        ]]);
    }

    public function updateCampaign(int $id, Request $request): JsonResponse
    {
        $partner = $this->currentPartner($request);
        if (! $partner) {
            return $this->notPartner();
        }

        $campaign = $partner->campaigns()->find($id);
        if (! $campaign) {
            return response()->json(['success' => false, 'message' => 'Campaign not found.'], 404);
        }

        $campaign->update($request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', 'in:active,paused'],
        ]));

        return response()->json(['success' => true, 'data' => [
            'campaign' => $this->formatCampaign($partner, $campaign),
        ]]);
    }

    /** @return array<string, mixed> */
    private function formatCampaign(Partner $partner, PartnerCampaign $campaign, ?object $earned = null): array
    {
        return [
            'id' => $campaign->id,
            'name' => $campaign->name,
            'slug' => $campaign->slug,
            'referral_code' => $campaign->referral_code,
            'status' => $campaign->status,
            'rate_bps' => $this->commissionPolicy->campaignRate($partner, $campaign),
            'link' => $this->referralLink($partner, $campaign),
            'visits' => (int) ($campaign->visits ?? 0),
            'registrations' => (int) ($campaign->registrations ?? 0),
            'transactions' => (int) ($earned->payments ?? 0),
            'commission_minor' => (int) ($earned->commission ?? 0),
            'created_at' => $campaign->created_at?->toIso8601String(),
        ];
    }

    /** Viewers whose payment has earned this partner a commission. */
    private function payingViewers(Partner $partner): \Illuminate\Database\Eloquent\Builder
    {
        return PartnerEarning::query()->select('viewer_user_id')
            ->where('partner_id', $partner->id)
            ->whereNotNull('viewer_user_id')
            ->whereNotIn('status', ['reversed'])
            ->distinct();
    }

    private function currentPartner(Request $request): ?Partner
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }

        $partner = $user->partnerProfile;

        return $partner && $partner->isActiveAt() ? $partner->load('user') : null;
    }

    private function notPartner(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Partner access is not active.'], 403);
    }

    private function formatPartner(Partner $partner): array
    {
        return [
            'id' => $partner->id,
            'display_name' => $partner->display_name,
            'slug' => $partner->slug,
            'referral_code' => $partner->referral_code,
            'profile_image' => $partner->profile_image,
            'profile_image_url' => $partner->profileImageUrl(),
            'bio' => $partner->bio,
            'status' => $partner->status,
            'social_links' => $partner->social_links ?? (object) [],
            'application_details' => $partner->application_details ?? (object) [],
            'applied_at' => $partner->created_at?->toIso8601String(),
            'commission_duration_days' => $partner->commission_duration_days,
            'payout_hold_days' => $partner->payout_hold_days,
            'minimum_payout_minor' => $partner->minimum_payout_minor,
        ];
    }

    private function formatBenefitOption(PartnerBenefitType $type, ?PartnerBenefit $benefit): array
    {
        return [
            'id' => $benefit?->id,
            'code' => $type->code,
            'name' => $type->name,
            'description' => $type->description,
            'available' => (bool) $type->globally_enabled,
            'enabled' => (bool) ($benefit?->enabled && $type->globally_enabled),
            'configuration' => array_replace(
                $type->default_configuration ?? [],
                $benefit?->configuration ?? [],
            ),
            'usage_count' => (int) ($benefit?->usage_count ?? 0),
            'conversion_count' => (int) ($benefit?->conversion_count ?? 0),
        ];
    }

    private function referralLink(Partner $partner, ?PartnerCampaign $campaign = null): string
    {
        $path = '/join/'.rawurlencode($partner->slug);
        if ($campaign) {
            $path .= '?campaign='.rawurlencode($campaign->referral_code);
        }

        return $this->frontendUrls->url($path);
    }

    private function formatDiscoveryPartner(Partner $partner): array
    {
        return [
            'id' => $partner->id,
            'display_name' => $partner->display_name,
            'slug' => $partner->slug,
            'referral_code' => $partner->referral_code,
            'profile_image' => $partner->profile_image,
            'profile_image_url' => $partner->profileImageUrl(),
        ];
    }

    private function formatEarning(PartnerEarning $earning): array
    {
        $transaction = $earning->transaction;
        $content = $transaction?->transactionable;

        return [
            'id' => $earning->id,
            'transaction_ref' => $transaction?->transaction_ref,
            'transaction_type' => $transaction?->type,
            'title' => $content?->title ?? $content?->name,
            'gross_amount_minor' => $this->canonicalAmount($earning->gross_amount_minor, $earning->gross_amount),
            'commissionable_amount_minor' => $this->canonicalAmount($earning->commissionable_amount_minor, $earning->commissionable_amount),
            'creator_amount_minor' => $this->canonicalAmount($earning->creator_amount_minor, $earning->creator_amount),
            'platform_share_before_partner_minor' => $this->canonicalAmount($earning->platform_share_before_partner_minor, $earning->platform_share_before_partner),
            'partner_rate_bps' => (int) $earning->partner_rate_bps,
            'partner_amount_minor' => $this->canonicalAmount($earning->partner_amount_minor, $earning->partner_amount),
            'platform_final_amount_minor' => $this->canonicalAmount($earning->platform_final_amount_minor, $earning->platform_final_amount),
            'status' => $earning->status,
            'earned_at' => $earning->earned_at?->toIso8601String(),
            'available_at' => $earning->available_at?->toIso8601String(),
            'campaign' => $earning->campaign?->name,
        ];
    }

    private function pagination($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ];
    }

    private function canonicalAmount(mixed $minor, mixed $major): int
    {
        $minor = (int) $minor;
        $major = (float) $major;

        // Early partner rows can predate the minor-unit columns and therefore
        // contain a zero default there while the canonical UGX amount is in
        // the decimal column. New rows populate both columns.
        return $minor !== 0 || $major == 0.0 ? $minor : (int) round($major);
    }

    private function sumCanonicalAmount($query, string $minorColumn, string $majorColumn): int
    {
        $total = 0;
        $rows = $query instanceof \Illuminate\Support\Collection
            ? $query
            : $query->get([$minorColumn, $majorColumn]);

        foreach ($rows as $row) {
            $total += $this->canonicalAmount($row->{$minorColumn}, $row->{$majorColumn});
        }

        return $total;
    }
}
