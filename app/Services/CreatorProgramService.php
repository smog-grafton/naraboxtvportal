<?php

namespace App\Services;

use App\Models\CreatorCommissionOverride;
use App\Models\CreatorPlan;
use App\Models\CreatorProcessingAddon;
use App\Models\CreatorProcessingProfile;
use App\Models\CreatorProgramSetting;
use App\Models\CreatorSubscription;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Resolves the single commercial policy used by creator UI, pricing, revenue
 * allocation and source processing. Browser-provided commission or encoder
 * values are never trusted.
 */
class CreatorProgramService
{
    /** @var array<string, mixed> */
    private const DEFAULT_SETTINGS = [
        'default_creator_profile' => '720-compact',
        'maximum_creator_resolution' => 720,
        'creator_fast_start' => true,
        'creator_hls_availability' => false,
        'creator_1080p_availability' => false,
        'maximum_source_size_bytes' => 21_474_836_480,
        'concurrent_jobs_per_creator' => 1,
        'revenue_share_priority' => 'standard',
        'creator_pro_priority' => 'high',
        'managed_creator_priority' => 'high',
        'retry_limit' => 3,
        'polling_interval_seconds' => 15,
        'creator_movie_min_purchase' => 500,
        'creator_movie_max_purchase' => 3_000,
        'creator_movie_min_rental' => 300,
        'creator_movie_max_rental' => 1_500,
        'creator_subscription_pool_bps' => 5_000,
        'narabox_subscription_retained_bps' => 5_000,
    ];

    /** @return array<string, mixed> */
    public function settings(): array
    {
        if (! Schema::hasTable('creator_program_settings')) {
            return self::DEFAULT_SETTINGS;
        }

        $stored = CreatorProgramSetting::query()->get(['key', 'value'])
            ->mapWithKeys(fn (CreatorProgramSetting $setting) => [$setting->key => $setting->value])
            ->all();

        return array_replace(self::DEFAULT_SETTINGS, $stored);
    }

    public function setting(string $key, mixed $fallback = null): mixed
    {
        $settings = $this->settings();

        return $settings[$key] ?? $fallback;
    }

    /** @param array<string, mixed> $values */
    public function updateSettings(array $values): void
    {
        if (! Schema::hasTable('creator_program_settings')) {
            return;
        }

        foreach ($values as $key => $value) {
            $existing = CreatorProgramSetting::query()->where('key', $key)->first();
            CreatorProgramSetting::updateOrCreate(
                ['key' => $key],
                [
                    'label' => $existing?->label ?? str($key)->replace('_', ' ')->title()->toString(),
                    'value' => $value,
                    'description' => $existing?->description,
                    'group_name' => $existing?->group_name ?? 'processing',
                ],
            );
        }
    }

    public function activeSubscription(User $user): ?CreatorSubscription
    {
        if (! Schema::hasTable('creator_subscriptions')) {
            return null;
        }

        return CreatorSubscription::query()
            ->with('plan.processingProfile')
            ->where('user_id', $user->id)
            ->current()
            ->latest('started_at')
            ->first();
    }

    public function planFor(User $user): CreatorPlan
    {
        $subscription = $this->activeSubscription($user);
        if ($subscription?->plan && $subscription->plan->is_active) {
            return $subscription->plan;
        }

        if (! Schema::hasTable('creator_plans')) {
            return new CreatorPlan([
                'name' => 'Revenue Share',
                'slug' => 'revenue-share',
                'monthly_price_minor' => 0,
                'creator_share_bps' => 7000,
                'narabox_share_bps' => 3000,
                'processing_priority' => 'standard',
                'concurrent_processing_limit' => 1,
                'is_active' => true,
                'metadata' => ['currency' => 'UGX'],
            ]);
        }

        $plan = CreatorPlan::query()
            ->with('processingProfile')
            ->active()
            ->where('slug', 'revenue-share')
            ->first();

        return $plan ?: new CreatorPlan([
            'name' => 'Revenue Share',
            'slug' => 'revenue-share',
            'monthly_price_minor' => 0,
            'creator_share_bps' => 7000,
            'narabox_share_bps' => 3000,
            'processing_priority' => 'standard',
            'concurrent_processing_limit' => 1,
            'is_active' => true,
            'metadata' => ['currency' => 'UGX'],
        ]);
    }

    public function ensureRevenueShareSubscription(User $user): CreatorSubscription
    {
        $current = $this->activeSubscription($user);
        if ($current) {
            return $current;
        }

        $plan = CreatorPlan::query()->active()->where('slug', 'revenue-share')->firstOrFail();

        return CreatorSubscription::create([
            'user_id' => $user->id,
            'creator_plan_id' => $plan->id,
            'started_at' => now(),
            'expires_at' => null,
            'status' => 'active',
            'amount_paid_minor' => 0,
            'payment_reference' => 'CRP-FREE-'.strtoupper(str()->random(12)),
            'auto_renew' => false,
            'metadata' => ['source' => 'default_revenue_share'],
        ]);
    }

    /** @return array{creator_share_bps: int, narabox_share_bps: int, source: string, override_id: ?int} */
    public function commissionFor(User $user, ?Model $content = null): array
    {
        $overrideQuery = CreatorCommissionOverride::query()
            ->effective()
            ->where('user_id', $user->id);

        if ($content) {
            $overrideQuery->where(function ($query) use ($content): void {
                $query->whereNull('content_type')
                    ->orWhere(function ($specific) use ($content): void {
                        $specific->where('content_type', $content::class)
                            ->where('content_id', $content->getKey());
                    });
            })->orderByRaw('CASE WHEN content_type IS NULL THEN 1 ELSE 0 END');
        } else {
            $overrideQuery->whereNull('content_type');
        }

        $override = $overrideQuery->latest('effective_from')->latest('id')->first();
        if ($override && ((int) $override->creator_share_bps + (int) $override->narabox_share_bps) === 10_000) {
            return [
                'creator_share_bps' => (int) $override->creator_share_bps,
                'narabox_share_bps' => (int) $override->narabox_share_bps,
                'source' => $override->content_type ? 'content_override' : 'creator_override',
                'override_id' => $override->id,
            ];
        }

        $plan = $this->planFor($user);

        return [
            'creator_share_bps' => (int) $plan->creator_share_bps,
            'narabox_share_bps' => (int) $plan->narabox_share_bps,
            'source' => 'creator_plan',
            'override_id' => null,
        ];
    }

    public function processingProfileFor(User $user, ?CreatorProcessingAddon $addon = null): CreatorProcessingProfile
    {
        $plan = $this->planFor($user);
        $profile = $plan->processingProfile;

        if (! $profile && Schema::hasTable('creator_processing_profiles')) {
            $profile = CreatorProcessingProfile::query()
                ->where('slug', (string) $this->setting('default_creator_profile', '720-compact'))
                ->where('is_active', true)
                ->first()
                ?: CreatorProcessingProfile::query()->where('is_creator_default', true)->first();
        }

        if (! $profile) {
            $profile = new CreatorProcessingProfile([
                'name' => '720 Compact',
                'slug' => '720-compact',
                'maximum_resolution' => 720,
                'fast_start' => true,
                'hls_enabled' => false,
                'enhanced_streaming' => false,
                'encoder_options' => [
                    'mode' => '720p_compact',
                    'rf' => 26,
                    'max_frame_rate' => 30,
                    'fast_start' => true,
                    'encoder_preset' => 'veryfast',
                    'require_compatible' => true,
                ],
                'is_creator_default' => true,
                'is_active' => true,
            ]);
        }

        if (! $addon) {
            return $profile;
        }

        if (! $addon->is_enabled || ! $addon->processingProfile) {
            throw ValidationException::withMessages([
                'processing_addon_id' => ['This processing option is not currently available.'],
            ]);
        }
        if (! $plan->enhanced_processing_eligibility) {
            throw ValidationException::withMessages([
                'processing_addon_id' => ['Your current plan is not eligible for enhanced processing.'],
            ]);
        }
        if ($addon->processingProfile->hls_enabled && ! (bool) $this->setting('creator_hls_availability', false)) {
            throw ValidationException::withMessages([
                'processing_addon_id' => ['Enhanced HLS delivery is not currently enabled by NaraBox.'],
            ]);
        }
        if ($addon->processingProfile->maximum_resolution > 720 && ! (bool) $this->setting('creator_1080p_availability', false)) {
            throw ValidationException::withMessages([
                'processing_addon_id' => ['1080p creator processing is not currently enabled by NaraBox.'],
            ]);
        }

        return $addon->processingProfile;
    }

    /** @return array<string, mixed> */
    public function processingConfiguration(User $user, ?CreatorProcessingAddon $addon = null): array
    {
        $profile = $this->processingProfileFor($user, $addon);
        $options = is_array($profile->encoder_options) ? $profile->encoder_options : [];
        $maximum = min(
            max(480, (int) $this->setting('maximum_creator_resolution', 720)),
            (int) $profile->maximum_resolution,
        );

        if ($maximum < (int) $profile->maximum_resolution) {
            $options['mode'] = 'custom';
            $options['target_height'] = $maximum;
        }
        $options['fast_start'] = (bool) $this->setting('creator_fast_start', $profile->fast_start);

        $plan = $this->planFor($user);

        return [
            'profile' => $profile,
            'processing' => $options,
            'maximum_resolution' => $maximum,
            'priority' => $this->priorityFor($user),
            'concurrent_limit' => max(1, min(
                max(1, (int) $plan->concurrent_processing_limit),
                max(1, (int) $this->setting('concurrent_jobs_per_creator', 1)),
            )),
            'maximum_source_bytes' => (int) $this->setting('maximum_source_size_bytes', self::DEFAULT_SETTINGS['maximum_source_size_bytes']),
            'retry_limit' => max(0, (int) $this->setting('retry_limit', 3)),
        ];
    }

    public function priorityFor(User $user): string
    {
        return match ($this->planFor($user)->slug) {
            'creator-pro' => (string) $this->setting('creator_pro_priority', 'high'),
            default => (string) $this->setting('revenue_share_priority', 'standard'),
        };
    }

    /** @return array{rent: array{min_minor:int,max_minor:int}, purchase: array{min_minor:int,max_minor:int}} */
    public function priceLimits(): array
    {
        $purchaseMin = max(0, (int) $this->setting('creator_movie_min_purchase', 500));
        $purchaseMax = max($purchaseMin, (int) $this->setting('creator_movie_max_purchase', 3_000));
        $rentMin = max(0, (int) $this->setting('creator_movie_min_rental', 300));
        $rentMax = max($rentMin, (int) $this->setting('creator_movie_max_rental', 1_500));

        return [
            'rent' => ['min_minor' => $rentMin, 'max_minor' => $rentMax],
            'purchase' => ['min_minor' => $purchaseMin, 'max_minor' => $purchaseMax],
        ];
    }

    public function subscriptionPoolBps(): int
    {
        return max(0, min(10_000, (int) $this->setting('creator_subscription_pool_bps', 5_000)));
    }

    /** @return array<string, mixed> */
    public function currentPlanPayload(User $user): array
    {
        $subscription = $this->activeSubscription($user);
        $plan = $subscription?->plan ?: $this->planFor($user);
        $commission = $this->commissionFor($user);

        return $this->planPayload($plan) + [
            'subscription_id' => $subscription?->id,
            'subscription_status' => $subscription?->status ?? 'active',
            'started_at' => $subscription?->started_at?->toIso8601String(),
            'expires_at' => $subscription?->expires_at?->toIso8601String(),
            'auto_renew' => (bool) ($subscription?->auto_renew ?? false),
            'creator_share_bps' => $commission['creator_share_bps'],
            'narabox_share_bps' => $commission['narabox_share_bps'],
            'commission_source' => $commission['source'],
        ];
    }

    /** @return array<string, mixed> */
    public function planPayload(CreatorPlan $plan): array
    {
        $profile = $plan->relationLoaded('processingProfile') ? $plan->processingProfile : $plan->processingProfile()->first();

        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'slug' => $plan->slug,
            'monthly_price_minor' => (int) $plan->monthly_price_minor,
            'currency' => data_get($plan->metadata, 'currency', 'UGX'),
            'creator_share_bps' => (int) $plan->creator_share_bps,
            'narabox_share_bps' => (int) $plan->narabox_share_bps,
            'processing_priority' => $plan->processing_priority,
            'default_processing_profile' => $profile ? [
                'id' => $profile->id,
                'name' => $profile->name,
                'slug' => $profile->slug,
                'maximum_resolution' => $profile->maximum_resolution,
                'fast_start' => $profile->fast_start,
                'hls_enabled' => $profile->hls_enabled,
            ] : null,
            'active_title_limit' => $plan->active_title_limit,
            'concurrent_processing_limit' => $plan->concurrent_processing_limit,
            'storage_allowance_bytes' => $plan->storage_allowance_bytes,
            'advanced_analytics' => $plan->advanced_analytics,
            'campaign_tools' => $plan->campaign_tools,
            'enhanced_processing_eligibility' => $plan->enhanced_processing_eligibility,
            'managed_assistance_eligibility' => $plan->managed_assistance_eligibility,
            'is_active' => $plan->is_active,
        ];
    }

    public function requestPlanChange(User $user, CreatorPlan $plan, bool $autoRenew = false): CreatorSubscription
    {
        if (! $plan->is_active) {
            throw ValidationException::withMessages(['plan_id' => ['This creator plan is not available.']]);
        }
        $current = $this->activeSubscription($user);
        if ($current?->creator_plan_id === $plan->id) {
            return $current;
        }

        if ((int) $plan->monthly_price_minor === 0) {
            $current?->update(['status' => 'cancelled']);

            return CreatorSubscription::create([
                'user_id' => $user->id,
                'creator_plan_id' => $plan->id,
                'started_at' => now(),
                'status' => 'active',
                'amount_paid_minor' => 0,
                'payment_reference' => 'CRP-FREE-'.strtoupper(str()->random(12)),
                'auto_renew' => false,
                'metadata' => ['source' => 'creator_portal'],
            ]);
        }

        return CreatorSubscription::updateOrCreate(
            ['user_id' => $user->id, 'creator_plan_id' => $plan->id, 'status' => 'pending'],
            [
                'amount_paid_minor' => (int) $plan->monthly_price_minor,
                'payment_reference' => 'CRP-'.strtoupper(str()->random(12)),
                'auto_renew' => $autoRenew,
                'metadata' => ['source' => 'creator_portal', 'requested_at' => Carbon::now()->toIso8601String()],
            ],
        );
    }
}
