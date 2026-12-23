<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentTransaction;
use App\Models\UserPurchase;
use App\Models\UserRental;
use App\Models\UserSubscription;
use App\Services\CatalogMetadataPresenter;
use App\Services\PaymentLifecycleService;
use App\Services\Storage\LaravelAssetUrlResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * @group Dashboard & Watch history
 *
 * User dashboard: subscription, rentals, purchases, transactions, watch history. Requires auth.
 */
class DashboardController extends Controller
{
    public function __construct(private readonly PaymentLifecycleService $paymentLifecycle) {}

    /**
     * Get current user dashboard
     *
     * High-level snapshot of the user’s account state and purchases for
     * powering the “Account / Dashboard” screen.
     *
     * Shape:
     * - `user`: basic profile + plan label and status
     * - `subscription`: active or most recent subscription (if any)
     * - `pending_subscription`: latest pending subscription payment (if any)
     * - `vault`:
     *   - `rentedIds`: ids of currently rented movies/TV shows
     *   - `purchasedIds`: ids of permanently owned movies/TV shows
     *   - `watchHistory`: recent watch history entries
     * - `rentals`: expanded list of active rentals
     * - `purchases`: expanded list of purchases
     * - `transactions`: all payment transactions with gateway and item info
     *
     * Plan semantics:
     * - `plan` (string) is a human label like `FREE`, `Daily Access`, `Monthly Access`
     * - `planStatus` is one of `NONE`, `ACTIVE`, `PENDING`, or any legacy status
     *
     * @authenticated
     *
     * @response 200 {
     *  "user": {
     *    "id": 1,
     *    "name": "Jane Doe",
     *    "email": "jane@example.com",
     *    "phone": "+256780000000",
     *    "avatar": null,
     *    "plan": "Monthly Access",
     *    "planStatus": "ACTIVE",
     *    "renewalDate": "2026-03-31"
     *  },
     *  "subscription": {
     *    "plan": "Monthly Access",
     *    "status": "ACTIVE",
     *    "started_at": "2026-03-01T20:00:00+03:00",
     *    "expires_at": "2026-03-31T20:00:00+03:00"
     *  },
     *  "pending_subscription": null,
     *  "vault": {
     *    "rentedIds": [193, 308],
     *    "purchasedIds": [1, 59],
     *    "watchHistory": [
     *      {
     *        "id": 1,
     *        "title": "Zootopia 2",
     *        "thumbnail": "https://portal.naraboxtv.com/storage/tmdb/posters/tmdb_f158459be819affd8c9f257f75a49f15.jpg",
     *        "episodeId": null,
     *        "progressSeconds": 1200,
     *        "lastWatched": "2026-03-10T20:15:30+03:00"
     *      }
     *    ]
     *  },
     *  "rentals": [
     *    {
     *      "id": 193,
     *      "media_id": 193,
     *      "media_type": "MOVIE",
     *      "title": "Shelter - VJ Junior",
     *      "thumbnail": "https://portal.naraboxtv.com/storage/tmdb/posters/tmdb_98ca49849b082b96c5424c2dfa69f648.jpg",
     *      "expires_at": "2026-03-15T20:00:00+03:00",
     *      "rented_at": "2026-03-14T20:00:00+03:00"
     *    }
     *  ],
     *  "purchases": [
     *    {
     *      "id": 59,
     *      "media_id": 59,
     *      "media_type": "MOVIE",
     *      "title": "Five Nights at Freddy's 2",
     *      "thumbnail": "https://portal.naraboxtv.com/storage/tmdb/posters/tmdb_9c202836afbe63c95f5f4e02196a7701.jpg",
     *      "purchased_at": "2026-03-01T10:00:00+03:00"
     *    }
     *  ],
     *  "transactions": [
     *    {
     *      "id": 701,
     *      "transaction_ref": "NBX-PWP-ABC123XYZ0-1710240000",
     *      "type": "SUBSCRIPTION",
     *      "amount": 8500,
     *      "status": "SUCCESS",
     *      "payment_gateway": {
     *        "id": 7,
     *        "name": "PawaPay",
     *        "display_name": "PawaPay Mobile Money"
     *      },
     *      "transactionable": null,
     *      "itemTitle": "Monthly Access Subscription",
     *      "created_at": "2026-03-01T09:59:00+03:00"
     *    }
     *  ]
     * }
     * @response 401 {
     *  "error": "Unauthorized"
     * }
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        // Do not repair or expire subscriptions while rendering a dashboard.
        // Playback, profile, TV and this page all use the same resolver.
        $entitlement = app(\App\Services\SubscriptionEntitlementService::class)->resolve($user);
        $subscription = $entitlement['subscription'];
        $subscriptionIsActive = $entitlement['has_active_subscription'];

        // Check for pending subscription payments
        $pendingSubscriptionPayment = PaymentTransaction::where('user_id', $user->id)
            ->where('type', 'SUBSCRIPTION')
            ->where('status', 'PENDING')
            ->with('subscriptionPlan')
            ->latest()
            ->first();
        if ($pendingSubscriptionPayment
            && $pendingSubscriptionPayment->paymentGateway?->type === 'AUTOMATIC'
            && $this->paymentLifecycle->effectiveLocalStatus($pendingSubscriptionPayment) === 'stale') {
            $pendingSubscriptionPayment = null;
        }

        // Get rentals (active and expired)
        $rentals = UserRental::where('user_id', $user->id)
            ->where('is_active', true)
            ->where('expires_at', '>', now())
            ->with(['rentable', 'transaction'])
            ->get()
            ->map(function ($rental) {
                return [
                    'id' => $rental->rentable_id,
                    'media_id' => $rental->rentable_id,
                    'media_type' => $rental->rentable_type === 'App\Models\Movie' ? 'MOVIE' : 'TV_SHOW',
                    ...$this->artwork($rental->rentable),
                    'expires_at' => $rental->expires_at->toIso8601String(),
                    'rented_at' => $rental->rented_at->toIso8601String(),
                ];
            });

        // Get purchases
        $purchases = UserPurchase::where('user_id', $user->id)
            ->with(['purchasable', 'transaction'])
            ->get()
            ->map(function ($purchase) {
                return [
                    'id' => $purchase->purchasable_id,
                    'media_id' => $purchase->purchasable_id,
                    'media_type' => $purchase->purchasable_type === 'App\Models\Movie' ? 'MOVIE' : 'TV_SHOW',
                    ...$this->artwork($purchase->purchasable),
                    'purchased_at' => $purchase->purchased_at->toIso8601String(),
                ];
            });

        // Get all transactions
        $transactions = PaymentTransaction::where('user_id', $user->id)
            ->with(['paymentGateway', 'transactionable', 'subscriptionPlan'])
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($transaction) {
                $itemTitle = 'Subscription';
                if ($transaction->transactionable) {
                    $itemTitle = $transaction->transactionable->title ?? 'Unknown';
                } elseif ($transaction->subscriptionPlan) {
                    $itemTitle = $transaction->subscriptionPlan->name.' Subscription';
                }

                return [
                    'id' => $transaction->id,
                    'transaction_ref' => $transaction->transaction_ref,
                    'type' => $transaction->type,
                    'amount' => $transaction->amount,
                    'status' => $transaction->status,
                    'state' => $this->paymentLifecycle->effectiveLocalStatus($transaction),
                    'provider_status' => $transaction->provider_status,
                    'provider_status_code' => $transaction->provider_status_code,
                    'provider_status_message' => $transaction->provider_status_message,
                    'payment_gateway' => [
                        'id' => $transaction->paymentGateway->id ?? null,
                        'name' => $transaction->paymentGateway->name ?? 'Unknown',
                        'display_name' => $transaction->paymentGateway->display_name ?? 'Unknown',
                    ],
                    'transactionable' => $transaction->transactionable ? [
                        'id' => $transaction->transactionable->id,
                        'title' => $transaction->transactionable->title ?? 'Unknown',
                    ] : null,
                    'itemTitle' => $itemTitle,
                    'created_at' => $transaction->created_at->toIso8601String(),
                ];
            });

        // Get watch history (if exists)
        $watchHistory = [];
        if (method_exists($user, 'watchHistory')) {
            $watchHistory = $user->watchHistory()
                ->with([
                    'media' => fn ($query) => $query->withoutGlobalScopes()->with('vj'),
                    'tvShow' => fn ($query) => $query->withoutGlobalScopes()->with('vj'),
                    'episode.season.tvShow' => fn ($query) => $query->withoutGlobalScopes()->with('vj'),
                ])
                ->orderBy('last_watched_at', 'desc')
                ->limit(20)
                ->get()
                ->filter(function ($history) {
                    $content = $history->media_type === 'TV_SHOW'
                        ? ($history->episode?->season?->tvShow ?? $history->tvShow)
                        : $history->media;

                    return $content && app(\App\Services\CatalogVisibilityService::class)->isVisible($content);
                })
                ->map(function ($history) {
                    $media = $history->media_type === 'TV_SHOW'
                        ? ($history->episode?->season?->tvShow ?? $history->tvShow)
                        : $history->media;
                    $isShow = $history->media_type === 'TV_SHOW';
                    $episode = $isShow ? $history->episode : null;

                    return [
                        'id' => $history->media_id,
                        'media_id' => $history->media_id,
                        // The history row knows; TV shows have no media_type of their own.
                        'media_type' => $isShow ? 'TV_SHOW' : ($media?->media_type ?? 'MOVIE'),
                        ...$this->artwork($media),
                        'episodeId' => $history->episode_id,
                        'episode' => $episode ? [
                            'season_number' => $episode->season?->number,
                            'episode_number' => $episode->number,
                            'title' => $episode->title,
                            'thumbnail' => $this->imageUrl($episode->thumbnail),
                        ] : null,
                        'progressSeconds' => $history->progress_seconds,
                        'totalSeconds' => $history->total_seconds,
                        'lastWatched' => $history->last_watched_at->toIso8601String(),
                    ];
                })->values()->toArray();
        }

        $planDisplayName = $entitlement['plan_name'];
        $planStatus = $entitlement['effective_status'];
        $subscriptionPayload = array_merge(
            collect($entitlement)->except('subscription', 'has_active_subscription')->all(),
            [
                // Legacy app aliases retained while richer authoritative fields
                // above distinguish ACTIVE, SCHEDULED, EXPIRED and CANCELLED.
                'plan' => $entitlement['plan_name'],
                'status' => $entitlement['effective_status'],
                'shared' => $entitlement['is_shared'],
            ],
        );

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar' => $user->avatar,
                'plan' => $planDisplayName,
                'planStatus' => $planStatus,
                'renewalDate' => $entitlement['expires_at'] ? now()->parse($entitlement['expires_at'])->format('Y-m-d') : null,
            ],
            'subscription' => $subscriptionPayload,
            'pending_subscription' => $pendingSubscriptionPayment ? [
                'plan' => $pendingSubscriptionPayment->subscriptionPlan->name ?? 'Unknown',
                'status' => 'PENDING',
                'transaction_ref' => $pendingSubscriptionPayment->transaction_ref,
                'amount' => $pendingSubscriptionPayment->amount,
            ] : null,
            'vault' => [
                'rentedIds' => $rentals->pluck('id')->toArray(),
                'purchasedIds' => $purchases->pluck('id')->toArray(),
                'watchHistory' => $watchHistory,
            ],
            'rentals' => $rentals,
            'purchases' => $purchases,
            'transactions' => $transactions,
        ])->header('Cache-Control', 'private, no-store')
            ->header('Vary', 'Authorization, X-NaraBox-Platform');
    }

    /**
     * What a card needs to show a title the way the rest of the catalogue does.
     *
     * @return array{title: string, slug: ?string, thumbnail: string, backdrop: ?string, logo: ?string, vj: ?string}
     */
    private function artwork(?Model $title): array
    {
        return [
            'title' => $title?->title ?? 'Unknown',
            'slug' => $title?->slug,
            'thumbnail' => $this->imageUrl($title?->thumbnail) ?? '',
            'backdrop' => $this->imageUrl($title?->backdrop),
            'logo' => CatalogMetadataPresenter::logoUrl($title?->logo),
            'vj' => $title?->vj?->name,
        ];
    }

    private function imageUrl(?string $path): ?string
    {
        return $path === null || trim($path) === '' ? null : app(LaravelAssetUrlResolver::class)->publicUrl($path);
    }
}
