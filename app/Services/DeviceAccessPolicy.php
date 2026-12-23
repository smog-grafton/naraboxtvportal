<?php

namespace App\Services;

use App\Models\SubscriptionGroupMember;
use App\Models\User;
use App\Models\UserSubscription;
use Illuminate\Http\Exceptions\HttpResponseException;

class DeviceAccessPolicy
{
    public function directSubscription(User $user): ?UserSubscription
    {
        return app(SubscriptionEntitlementService::class)->activeDirect($user);
    }

    public function subscription(User $user): ?UserSubscription
    {
        return app(SubscriptionEntitlementService::class)->activeSubscription($user);
    }

    /** Preserve paid legacy/manual grants until an administrator assigns a modern plan. */
    private function legacyPlanName(User $user): ?string
    {
        $legacy = \App\Models\Subscription::where('user_id', $user->id)->whereRaw("UPPER(status) = 'ACTIVE'")
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>', now()))->latest('end_date')->first();
        if ($legacy) {
            return $legacy->plan ?: 'Active subscription';
        }
        $hasLedger = UserSubscription::where('user_id', $user->id)->exists() || \App\Models\Subscription::where('user_id', $user->id)->exists();
        if (! $hasLedger && strtoupper((string) $user->plan_status) === 'ACTIVE' && strtoupper((string) $user->plan) !== 'FREE'
            && (! $user->renewal_date || $user->renewal_date->isFuture())) {
            return $user->plan ?: 'Active subscription';
        }

        return null;
    }

    public function capabilities(User $user): array
    {
        $subscription = $this->subscription($user);
        $settings = app(DeviceSettings::class)->all();
        $plan = $subscription?->subscriptionPlan;
        $legacyPlan = $plan ? null : $this->legacyPlanName($user);

        return [
            'plan_name' => $plan?->name ?? $legacyPlan ?? 'Free account',
            'max_linked_devices' => $plan ? $plan->max_linked_devices : ($legacyPlan ? null : $settings['default_free_account_device_limit']),
            'max_concurrent_streams' => $plan ? $plan->max_concurrent_streams : ($legacyPlan ? null : $settings['default_free_account_stream_limit']),
            'pairing_enabled' => $settings['pairing_enabled'] && (! $plan || $plan->device_pairing_enabled),
            'subscription_sharing_enabled' => $settings['sharing_enabled'] && (bool) $plan?->subscription_sharing_enabled
                && $subscription?->user_id === $user->id,
            'max_shared_members' => (int) ($plan?->max_shared_members ?? 0),
            'shared_subscription' => $subscription && $subscription->user_id !== $user->id,
            'stream_owner_user_id' => $subscription?->user_id ?? $user->id,
        ];
    }

    public static function fail(string $code, string $message, int $status = 409, array $details = []): never
    {
        throw new HttpResponseException(response()->json([
            'code' => $code, 'error' => $message, 'message' => $message, 'details' => $details,
            'data' => ['status' => match ($code) {
                'PAIRING_CODE_EXPIRED' => 'EXPIRED', 'PAIRING_ALREADY_USED' => 'CONSUMED', default => $code
            }],
        ], $status)->header('Cache-Control', 'no-store'));
    }
}
