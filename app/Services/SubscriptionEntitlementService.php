<?php

namespace App\Services;

use App\Models\PaymentTransaction;
use App\Models\Subscription;
use App\Models\SubscriptionEntitlementOperation;
use App\Models\SubscriptionGrant;
use App\Models\SubscriptionGroupMember;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserSubscription;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The authoritative resolver and writer for subscription access.
 *
 * `users.plan`, `users.plan_status`, and `users.renewal_date` are compatibility
 * projections only.  They are updated here after a durable ledger operation and
 * are never consulted for a user who already has ledger history.
 *
 * Different plans bought during active access are scheduled after the current
 * entitlement.  We never replace a paid plan or its device/sharing rights in
 * the middle of a paid period.
 */
class SubscriptionEntitlementService
{
    /** @return array<string, mixed> */
    public function resolve(User $user, bool $includeShared = true): array
    {
        $now = now();
        $active = $this->activeDirect($user);
        $shared = false;

        if (! $active && $includeShared && app(DeviceSettings::class)->get('sharing_enabled')) {
            $member = SubscriptionGroupMember::query()
                ->with('group.owner')
                ->where('user_id', $user->id)
                ->where('status', 'ACTIVE')
                ->first();
            if ($member?->group?->status === 'ACTIVE' && $member->group->owner) {
                $ownerSubscription = $this->activeDirect($member->group->owner);
                if ($ownerSubscription?->subscriptionPlan?->subscription_sharing_enabled) {
                    $eligible = $member->group->members()
                        ->where('status', 'ACTIVE')
                        ->orderBy('joined_at')
                        ->orderBy('id')
                        ->limit((int) $ownerSubscription->subscriptionPlan->max_shared_members)
                        ->pluck('user_id');
                    if ($eligible->contains($user->id)) {
                        $active = $ownerSubscription;
                        $shared = true;
                    }
                }
            }
        }

        $pending = PaymentTransaction::query()
            ->where('user_id', $user->id)
            ->where('type', 'SUBSCRIPTION')
            ->where('status', 'PENDING')
            ->exists();

        if ($active) {
            return $this->payload($active, $shared, 'ACTIVE', $pending, 'ACTIVE_ENTITLEMENT');
        }

        $scheduled = UserSubscription::query()
            ->with('subscriptionPlan')
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['CANCELLED', 'REVOKED'])
            ->where('started_at', '>', $now)
            ->where('expires_at', '>', $now)
            ->orderBy('started_at')
            ->orderBy('id')
            ->first();
        if ($scheduled) {
            return $this->payload($scheduled, false, 'SCHEDULED', $pending, 'ENTITLEMENT_SCHEDULED');
        }

        // Legacy history is an explicit compatibility path.  It is never used
        // to revive a user who has modern ledger records.
        $hasModernLedger = UserSubscription::query()->where('user_id', $user->id)->exists();
        if (! $hasModernLedger) {
            $legacy = Subscription::query()
                ->where('user_id', $user->id)
                ->whereRaw("UPPER(status) = 'ACTIVE'")
                ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>', $now))
                ->latest('end_date')
                ->first();
            if ($legacy) {
                return [
                    'has_active_subscription' => true,
                    'subscription_id' => null,
                    'plan_id' => null,
                    'plan_name' => $legacy->plan ?: 'Active subscription',
                    'entitlement_source' => 'LEGACY',
                    'effective_status' => 'ACTIVE',
                    'started_at' => $legacy->start_date?->toIso8601String(),
                    'expires_at' => $legacy->end_date?->toIso8601String(),
                    'is_shared' => false,
                    'pending_payment' => $pending,
                    'access_reason_code' => 'LEGACY_ENTITLEMENT',
                    'subscription' => null,
                ];
            }

            $manual = strtoupper((string) $user->plan_status) === 'ACTIVE'
                && strtoupper((string) $user->plan) !== 'FREE'
                && (! $user->renewal_date || $user->renewal_date->isFuture());
            if ($manual) {
                return [
                    'has_active_subscription' => true,
                    'subscription_id' => null,
                    'plan_id' => null,
                    'plan_name' => $user->plan ?: 'Active subscription',
                    'entitlement_source' => 'LEGACY_MANUAL',
                    'effective_status' => 'ACTIVE',
                    'started_at' => null,
                    'expires_at' => $user->renewal_date?->toIso8601String(),
                    'is_shared' => false,
                    'pending_payment' => $pending,
                    'access_reason_code' => 'LEGACY_MANUAL_ENTITLEMENT',
                    'subscription' => null,
                ];
            }
        }

        $latest = UserSubscription::query()
            ->with('subscriptionPlan')
            ->where('user_id', $user->id)
            ->latest('expires_at')
            ->latest('id')
            ->first();
        if ($latest) {
            $status = $latest->status === 'CANCELLED' || $latest->status === 'REVOKED' ? 'CANCELLED' : 'EXPIRED';
            return $this->payload($latest, false, $status, $pending, $status === 'CANCELLED' ? 'ENTITLEMENT_CANCELLED' : 'ENTITLEMENT_EXPIRED');
        }

        return [
            'has_active_subscription' => false,
            'subscription_id' => null,
            'plan_id' => null,
            'plan_name' => 'FREE',
            'entitlement_source' => null,
            'effective_status' => 'NONE',
            'started_at' => null,
            'expires_at' => null,
            'is_shared' => false,
            'pending_payment' => $pending,
            'access_reason_code' => $pending ? 'PAYMENT_PENDING' : 'NO_ENTITLEMENT',
            'subscription' => null,
        ];
    }

    public function activeDirect(User $user): ?UserSubscription
    {
        return UserSubscription::query()
            ->with('subscriptionPlan')
            ->where('user_id', $user->id)
            // A due scheduled row is treated as effective immediately so a
            // scheduler delay can never create a playback gap. The lifecycle
            // command promotes it to ACTIVE shortly afterwards.
            ->whereIn('status', ['ACTIVE', 'SCHEDULED'])
            ->where('started_at', '<=', now())
            ->where('expires_at', '>', now())
            ->latest('started_at')
            ->latest('id')
            ->first();
    }

    public function activeSubscription(User $user): ?UserSubscription
    {
        $resolved = $this->resolve($user);
        return $resolved['has_active_subscription'] ? $resolved['subscription'] : null;
    }

    /** Promote due scheduled periods and refresh their compatibility projections. */
    public function activateDueScheduled(): int
    {
        return DB::transaction(function (): int {
            $ids = UserSubscription::query()
                ->where('status', 'SCHEDULED')
                ->where('started_at', '<=', now())
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->pluck('id');
            if ($ids->isEmpty()) {
                return 0;
            }
            UserSubscription::query()->whereIn('id', $ids)->update(['status' => 'ACTIVE']);
            User::query()->whereIn('id', UserSubscription::query()->whereIn('id', $ids)->pluck('user_id')->unique())
                ->lockForUpdate()->get()->each(fn (User $user) => $this->projectLegacyFieldsLocked($user));
            return $ids->count();
        }, 3);
    }

    /**
     * Fulfil one independently verified subscription payment exactly once.
     * The parent user row is locked, rather than only an existing subscription,
     * so concurrent first payments cannot create competing active rows.
     */
    public function fulfilPaidPayment(PaymentTransaction $transaction): UserSubscription
    {
        return DB::transaction(function () use ($transaction): UserSubscription {
            $payment = PaymentTransaction::query()
                ->with('subscriptionPlan')
                ->lockForUpdate()
                ->findOrFail($transaction->id);
            $user = User::query()->lockForUpdate()->findOrFail($payment->user_id);
            $plan = $payment->subscriptionPlan;
            if (! $plan) {
                throw new \LogicException('A subscription payment requires a subscription plan.');
            }

            $operation = SubscriptionEntitlementOperation::query()
                ->where('payment_transaction_id', $payment->id)
                ->lockForUpdate()
                ->first();
            if ($operation?->subscription) {
                return $operation->subscription->loadMissing('subscriptionPlan');
            }

            $subscription = $this->applyPeriodLocked(
                user: $user,
                plan: $plan,
                durationDays: (int) $plan->duration_days,
                source: 'PAID',
                transactionId: $payment->id,
                preferredStart: now(),
            );

            SubscriptionEntitlementOperation::create([
                'user_id' => $user->id,
                'user_subscription_id' => $subscription->id,
                'payment_transaction_id' => $payment->id,
                'operation_type' => 'PAID_RENEWAL',
                'operation_key' => 'payment:'.$payment->id.':subscription',
                'purchased_duration_days' => (int) $plan->duration_days,
                'payment_amount' => $payment->amount,
                'currency' => strtoupper((string) data_get($payment->raw_request, 'currency', 'UGX')),
                'plan_snapshot' => $this->planSnapshot($plan),
                'previous_started_at' => $subscription->getAttribute('_previous_started_at'),
                'previous_expires_at' => $subscription->getAttribute('_previous_expires_at'),
                'resulting_started_at' => $subscription->started_at,
                'resulting_expires_at' => $subscription->expires_at,
                'fulfilled_at' => now(),
            ]);

            $this->projectLegacyFieldsLocked($user);

            return $subscription->fresh('subscriptionPlan');
        }, 3);
    }

    /**
     * Create a non-financial entitlement.  `duration_days` is deliberately
     * explicit for authorised compensation while normal grants use plan periods.
     * @param array<string, mixed> $data
     */
    public function grant(User $beneficiary, SubscriptionPlan $plan, array $data, ?User $actor = null): SubscriptionGrant
    {
        $key = trim((string) ($data['idempotency_key'] ?? ''));
        if ($key === '') {
            throw new \InvalidArgumentException('An administrative entitlement grant requires an idempotency key.');
        }
        $periods = max(1, (int) ($data['periods'] ?? 1));
        $duration = isset($data['duration_days']) && $data['duration_days'] !== null
            ? max(1, (int) $data['duration_days'])
            : max(1, (int) $plan->duration_days * $periods);

        return DB::transaction(function () use ($beneficiary, $plan, $data, $actor, $key, $duration): SubscriptionGrant {
            $existing = SubscriptionGrant::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing) {
                if ((int) $existing->user_id !== (int) $beneficiary->id || (int) $existing->subscription_plan_id !== (int) $plan->id) {
                    throw new \LogicException('This grant idempotency key belongs to different entitlement parameters.');
                }
                return $existing;
            }

            $user = User::query()->lockForUpdate()->findOrFail($beneficiary->id);
            $before = $this->resolve($user, false);
            $requestedStart = ! empty($data['starts_at']) ? now()->parse($data['starts_at']) : now();
            if ((bool) ($data['replace_existing'] ?? false)) {
                if (! (bool) ($data['confirm_replace'] ?? false)) {
                    throw new \LogicException('Replacing access requires explicit confirmation.');
                }
                $paidAccess = UserSubscription::query()
                    ->where('user_id', $user->id)
                    ->whereIn('status', ['ACTIVE', 'SCHEDULED'])
                    ->where(function ($query): void {
                        $query->where('entitlement_source', 'PAID')->orWhereNotNull('transaction_id');
                    })
                    ->lockForUpdate()
                    ->exists();
                if ($paidAccess) {
                    throw new \LogicException('Paid access cannot be replaced. Schedule the requested plan change instead.');
                }
                // Replacement is allowed only for non-financial grants; their
                // original audit records remain immutable and visible.
                UserSubscription::query()
                    ->where('user_id', $user->id)
                    ->whereIn('status', ['ACTIVE', 'SCHEDULED'])
                    ->lockForUpdate()
                    ->update(['status' => 'CANCELLED', 'revoked_at' => now()]);
            }
            $grant = SubscriptionGrant::create([
                'user_id' => $user->id,
                'subscription_plan_id' => $plan->id,
                'actor_user_id' => $actor?->id,
                'grant_type' => strtoupper((string) ($data['grant_type'] ?? 'ADMINISTRATIVE_ADJUSTMENT')),
                'origin' => strtoupper((string) ($data['origin'] ?? 'ADMIN')),
                'idempotency_key' => $key,
                'external_reference' => $data['external_reference'] ?? null,
                'reason' => (string) ($data['reason'] ?? 'Administrative entitlement grant'),
                'administrative_notes' => $data['notes'] ?? null,
                'previous_entitlement' => Arr::except($before, ['subscription']),
                'resulting_entitlement' => [],
                'starts_at' => $requestedStart,
                'expires_at' => $requestedStart->copy()->addDays($duration),
            ]);

            $subscription = $this->applyPeriodLocked(
                user: $user,
                plan: $plan,
                durationDays: $duration,
                source: strtoupper((string) ($data['grant_type'] ?? 'ADMINISTRATIVE_ADJUSTMENT')),
                transactionId: null,
                preferredStart: $requestedStart,
                grantId: $grant->id,
                // A deliberately future-dated grant is a separate scheduled
                // period, never an accidental extension of today's access.
                extendExisting: (bool) ($data['extend_existing'] ?? false) && $requestedStart->lte(now()),
            );

            $after = $this->resolve($user, false);
            $grant->update([
                'subscription_id' => $subscription->id,
                'starts_at' => $subscription->started_at,
                'expires_at' => $subscription->expires_at,
                'resulting_entitlement' => Arr::except($after, ['subscription']),
            ]);
            SubscriptionEntitlementOperation::create([
                'user_id' => $user->id,
                'user_subscription_id' => $subscription->id,
                'subscription_grant_id' => $grant->id,
                'operation_type' => 'ADMIN_GRANT',
                'operation_key' => 'grant:'.$grant->id,
                'purchased_duration_days' => $duration,
                'plan_snapshot' => $this->planSnapshot($plan),
                'previous_started_at' => $subscription->getAttribute('_previous_started_at'),
                'previous_expires_at' => $subscription->getAttribute('_previous_expires_at'),
                'resulting_started_at' => $subscription->started_at,
                'resulting_expires_at' => $subscription->expires_at,
                'fulfilled_at' => now(),
            ]);
            $this->projectLegacyFieldsLocked($user);

            return $grant->fresh(['plan', 'subscription', 'actor']);
        }, 3);
    }

    /** Revoke only the grant's own period; unrelated paid time is preserved. */
    public function revokeGrant(SubscriptionGrant $grant, ?User $actor, string $reason): SubscriptionGrant
    {
        return DB::transaction(function () use ($grant, $actor, $reason): SubscriptionGrant {
            $lockedGrant = SubscriptionGrant::query()->lockForUpdate()->findOrFail($grant->id);
            if ($lockedGrant->revoked_at) {
                return $lockedGrant;
            }
            $user = User::query()->lockForUpdate()->findOrFail($lockedGrant->user_id);
            $operation = SubscriptionEntitlementOperation::query()
                ->where('subscription_grant_id', $lockedGrant->id)
                ->lockForUpdate()
                ->first();
            $subscription = $lockedGrant->subscription_id
                ? UserSubscription::query()->lockForUpdate()->find($lockedGrant->subscription_id)
                : null;

            // A grant can be shortened only when its own operation is still the
            // tail of that entitlement.  Otherwise revocation is audited but
            // intentionally does not touch a later paid renewal.
            if ($operation && $subscription && $subscription->expires_at?->equalTo($operation->resulting_expires_at)) {
                if ($operation->previous_expires_at) {
                    $subscription->update([
                        'started_at' => $operation->previous_started_at ?? $subscription->started_at,
                        'expires_at' => $operation->previous_expires_at,
                        'status' => $operation->previous_expires_at->gt(now()) ? 'ACTIVE' : 'EXPIRED',
                    ]);
                } elseif ($subscription->grant_id === $lockedGrant->id) {
                    $subscription->update(['status' => 'REVOKED', 'revoked_at' => now()]);
                }
            }
            $lockedGrant->update([
                'revoked_at' => now(),
                'revoked_by' => $actor?->id,
                'revocation_reason' => $reason,
            ]);
            $this->projectLegacyFieldsLocked($user);

            return $lockedGrant->fresh(['subscription', 'plan']);
        }, 3);
    }

    /** @return array<string, mixed> */
    private function payload(UserSubscription $subscription, bool $shared, string $status, bool $pending, string $reason): array
    {
        $subscription->loadMissing('subscriptionPlan');
        return [
            'has_active_subscription' => $status === 'ACTIVE',
            'subscription_id' => $subscription->id,
            'plan_id' => $subscription->subscription_plan_id ? (int) $subscription->subscription_plan_id : null,
            'plan_name' => $subscription->subscriptionPlan?->name ?? 'Unknown',
            'entitlement_source' => $subscription->entitlement_source ?: 'PAID',
            'effective_status' => $status,
            'started_at' => $subscription->started_at?->toIso8601String(),
            'expires_at' => $subscription->expires_at?->toIso8601String(),
            'is_shared' => $shared,
            'pending_payment' => $pending,
            'access_reason_code' => $reason,
            'subscription' => $subscription,
        ];
    }

    private function applyPeriodLocked(
        User $user,
        SubscriptionPlan $plan,
        int $durationDays,
        string $source,
        ?int $transactionId,
        CarbonInterface $preferredStart,
        ?int $grantId = null,
        bool $extendExisting = true,
    ): UserSubscription {
        $now = now();
        UserSubscription::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['ACTIVE', 'SCHEDULED'])
            ->where('expires_at', '<=', $now)
            ->lockForUpdate()
            ->update(['status' => 'EXPIRED']);

        $active = UserSubscription::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['ACTIVE', 'SCHEDULED'])
            ->where('started_at', '<=', $now)
            ->where('expires_at', '>', $now)
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if ($active && $active->subscription_plan_id === $plan->id && $extendExisting) {
            $previousStart = $active->started_at;
            $previousExpiry = $active->expires_at;
            // This is the critical renewal invariant: an extension starts from
            // the prior end, while retaining the original entitlement start.
            $active->update([
                'transaction_id' => $transactionId ?? $active->transaction_id,
                'expires_at' => $previousExpiry->copy()->addDays($durationDays),
                'entitlement_source' => $source,
                'grant_id' => $grantId ?? $active->grant_id,
            ]);
            $active->setAttribute('_previous_started_at', $previousStart);
            $active->setAttribute('_previous_expires_at', $previousExpiry);
            return $active->fresh()->setAttribute('_previous_started_at', $previousStart)
                ->setAttribute('_previous_expires_at', $previousExpiry);
        }

        // Different-plan purchases are never an in-place downgrade/upgrade.
        // They become a scheduled plan period after paid access ends. A future
        // administrator grant also remains intentionally scheduled.
        $start = $active ? $active->expires_at->copy() : $preferredStart->copy();
        // Multiple different-plan purchases form consecutive periods instead
        // of colliding at the same expiration boundary.
        $tail = UserSubscription::query()
            ->where('user_id', $user->id)
            ->where('status', 'SCHEDULED')
            ->where('expires_at', '>', $now)
            ->orderByDesc('expires_at')
            ->lockForUpdate()
            ->first();
        if ($tail && $tail->expires_at->gt($start)) {
            $start = $tail->expires_at->copy();
        }
        $scheduled = $start->gt($now);
        $subscription = UserSubscription::create([
            'user_id' => $user->id,
            'subscription_plan_id' => $plan->id,
            'transaction_id' => $transactionId,
            'entitlement_source' => $source,
            'grant_id' => $grantId,
            'started_at' => $start,
            'expires_at' => $start->copy()->addDays($durationDays),
            'status' => $scheduled ? 'SCHEDULED' : 'ACTIVE',
            'auto_renew' => false,
        ]);
        $subscription->setAttribute('_previous_started_at', null);
        $subscription->setAttribute('_previous_expires_at', null);
        return $subscription;
    }

    private function projectLegacyFieldsLocked(User $user): void
    {
        $effective = $this->resolve($user, false);
        if ($effective['has_active_subscription']) {
            $user->update([
                'plan' => $effective['plan_name'],
                'plan_status' => 'ACTIVE',
                'renewal_date' => $effective['expires_at'] ? now()->parse($effective['expires_at'])->toDateString() : null,
            ]);
            return;
        }
        if ($effective['effective_status'] === 'EXPIRED') {
            $user->update(['plan' => 'FREE', 'plan_status' => 'EXPIRED', 'renewal_date' => null]);
            return;
        }
        // users.plan_status cannot represent SCHEDULED. Keep legacy clients
        // conservative; modern clients receive the exact future period above.
        $user->update(['plan' => 'FREE', 'plan_status' => 'NONE', 'renewal_date' => null]);
    }

    /** @return array<string, mixed> */
    private function planSnapshot(SubscriptionPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'slug' => $plan->slug,
            'duration_days' => (int) $plan->duration_days,
            'price' => (string) $plan->price,
            'features' => $plan->features,
        ];
    }
}
