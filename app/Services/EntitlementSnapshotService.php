<?php

namespace App\Services;

use App\Models\CreatorMonetizationSetting;
use App\Models\Movie;
use App\Models\PaymentTransaction;
use App\Models\TVShow;
use App\Models\User;
use App\Models\UserPurchase;
use App\Models\UserRental;

/**
 * Builds the private, account-wide entitlement data used for catalogue
 * presentation. It deliberately does not make an authorization decision for
 * a particular title: MediaAccessService remains the source of truth for
 * playback, downloads, and protected actions.
 */
class EntitlementSnapshotService
{
    public function __construct(
        private readonly MediaAccessService $mediaAccess,
        private readonly PendingPaymentResolverService $pendingPayments,
    ) {}

    /** @return array<string, mixed> */
    public function for(User $user): array
    {
        $now = now();
        $resolvedSubscription = app(SubscriptionEntitlementService::class)->resolve($user);
        $subscription = $resolvedSubscription['has_active_subscription'] ? $resolvedSubscription : null;

        // These are account-wide, indexed lookups. Catalogue cards use the
        // resulting composite key in memory instead of calling /access/check
        // independently for every title in a rail.
        $purchases = UserPurchase::query()
            ->where('user_id', $user->id)
            ->whereIn('purchasable_type', [Movie::class, TVShow::class])
            ->orderByDesc('purchased_at')
            ->get(['purchasable_type', 'purchasable_id', 'purchased_at'])
            ->map(fn (UserPurchase $purchase) => $this->mediaReference(
                $purchase->purchasable_type,
                $purchase->purchasable_id,
                ['purchased_at' => $purchase->purchased_at?->toIso8601String()],
            ))
            ->filter()
            ->values()
            ->all();

        // Expiry is checked in the query even if scheduled cleanup has not
        // run yet. This endpoint never turns an expired rental into access.
        $rentals = UserRental::query()
            ->where('user_id', $user->id)
            ->whereIn('rentable_type', [Movie::class, TVShow::class])
            ->where('is_active', true)
            ->where('expires_at', '>', $now)
            ->orderBy('expires_at')
            ->get(['rentable_type', 'rentable_id', 'expires_at'])
            ->map(fn (UserRental $rental) => $this->mediaReference(
                $rental->rentable_type,
                $rental->rentable_id,
                ['expires_at' => $rental->expires_at?->toIso8601String()],
            ))
            ->filter()
            ->values()
            ->all();

        $pending = $this->pendingPayments
            ->blockingTransactionsForUser($user->id)
            ->map(fn (PaymentTransaction $transaction) => $this->pendingReference($transaction))
            ->filter()
            ->values();

        // Plan mappings are catalogue configuration rather than user data,
        // but including the small list here lets old catalogue responses (that
        // predate plan-scope fields) still make the same conservative decision
        // as MediaAccessService. It is only needed for active subscribers.
        $scopedMedia = $subscription
            ? CreatorMonetizationSetting::query()
                ->whereIn('content_type', [Movie::class, TVShow::class])
                ->get([
                    'content_type',
                    'content_id',
                    'subscription_enabled',
                    'status',
                    'subscription_plan_ids',
                ])
                ->map(function (CreatorMonetizationSetting $setting) {
                    $reference = $this->mediaReference($setting->content_type, $setting->content_id);
                    if (! $reference) {
                        return null;
                    }

                    $planIds = array_values(array_unique(array_map(
                        'intval',
                        is_array($setting->subscription_plan_ids) ? $setting->subscription_plan_ids : [],
                    )));
                    // An incomplete/not-approved scope is intentionally sent
                    // as an empty explicit mapping. Clients treat it as not
                    // included rather than assuming a subscriber can play a
                    // title which MediaAccessService will reject.
                    $reference['plan_ids'] = $setting->subscription_enabled && $setting->status === 'approved'
                        ? $planIds
                        : [];

                    return $reference;
                })
                ->filter()
                ->values()
                ->all()
            : [];

        return [
            'server_now' => $now->toIso8601String(),
            'subscription' => [
                'active' => $subscription !== null,
                'id' => $resolvedSubscription['subscription_id'],
                'source' => $resolvedSubscription['entitlement_source'],
                'status' => $resolvedSubscription['effective_status'],
                'plan_id' => $subscription['plan_id'] ?? null,
                'plan_name' => $resolvedSubscription['plan_name'],
                'started_at' => $resolvedSubscription['started_at'],
                'expires_at' => $resolvedSubscription['expires_at'],
                'is_shared' => $resolvedSubscription['is_shared'],
                'access_reason_code' => $resolvedSubscription['access_reason_code'],
                // A legacy/manual grant covers normal premium titles, but can
                // never be assumed to satisfy a modern plan-restricted title.
                'supports_plan_scopes' => ($subscription['plan_id'] ?? null) !== null,
                'scoped_media' => $scopedMedia,
            ],
            'purchases' => $purchases,
            'rentals' => $rentals,
            'pending' => [
                'subscription' => $pending->contains(fn (array $item) => $item['kind'] === 'SUBSCRIPTION'),
                'media' => $pending
                    ->filter(fn (array $item) => $item['kind'] === 'MEDIA')
                    ->map(fn (array $item) => [
                        'media_type' => $item['media_type'],
                        'media_id' => $item['media_id'],
                    ])
                    ->values()
                    ->all(),
            ],
        ];
    }

    /** @param array<string, mixed> $extra */
    private function mediaReference(string $modelType, int $id, array $extra = []): ?array
    {
        $mediaType = match ($modelType) {
            Movie::class => 'MOVIE',
            TVShow::class => 'TV_SHOW',
            default => null,
        };

        if (! $mediaType) {
            return null;
        }

        return array_merge([
            'media_type' => $mediaType,
            'media_id' => (int) $id,
        ], $extra);
    }

    /** @return array<string, mixed>|null */
    private function pendingReference(PaymentTransaction $transaction): ?array
    {
        if (strtoupper((string) $transaction->type) === 'SUBSCRIPTION') {
            return ['kind' => 'SUBSCRIPTION'];
        }

        $reference = $this->mediaReference(
            (string) $transaction->transactionable_type,
            (int) $transaction->transactionable_id,
        );

        return $reference ? array_merge(['kind' => 'MEDIA'], $reference) : null;
    }
}
