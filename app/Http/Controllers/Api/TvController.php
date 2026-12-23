<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\Genre;
use App\Models\LiveStream;
use App\Models\Movie;
use App\Models\PaymentTransaction;
use App\Models\SubscriptionPlan;
use App\Models\TvCheckoutSession;
use App\Models\TvDevice;
use App\Models\TvDeviceCode;
use App\Models\TVShow;
use App\Models\User;
use App\Models\UserPurchase;
use App\Models\UserRental;
use App\Models\UserSubscription;
use App\Models\VJ;
use App\Models\WatchHistory;
use App\Services\AccountSecurityService;
use App\Services\AuthSessionService;
use App\Services\FrontendUrlService;
use App\Services\PaymentApprovalService;
use App\Services\RecommendationService;
use App\Support\EditorialArticlePresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TvController extends Controller
{
    public function __construct(
        private readonly EditorialArticlePresenter $articlePresenter,
        private readonly AuthSessionService $authSessions,
        private readonly FrontendUrlService $frontendUrls,
    ) {}

    public function issueDeviceCode(Request $request): JsonResponse
    {
        return response()->json(['data' => app(\App\Services\DevicePairingService::class)->issue($request)])->header('Cache-Control', 'no-store');
    }

    public function pollDeviceCode(Request $request): JsonResponse
    {
        $data = app(\App\Services\DevicePairingService::class)->poll($request);
        if (isset($data['user'])) $data['user'] = $this->formatUser($data['user']);
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store');
    }

    public function inspectDeviceCode(Request $request): JsonResponse
    {
        return response()->json(['data' => app(\App\Services\DevicePairingService::class)->inspect($request)])->header('Cache-Control', 'no-store');
    }

    public function activateDeviceCode(Request $request): JsonResponse
    {
        return response()->json(['data' => app(\App\Services\DevicePairingService::class)->approve($request)])->header('Cache-Control', 'no-store');
    }

    public function cancelDeviceCode(Request $request): JsonResponse
    {
        return response()->json(['data' => app(\App\Services\DevicePairingService::class)->cancel($request)]);
    }

    public function home(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::guard('sanctum')->user();

        $this->touchExistingDevice($request, $user);

        // Keep legacy null statuses visible, matching the existing TV discovery rails.
        $visibleHomeMedia = static fn ($query) => $query
            ->where('is_active', true)
            ->visibleOnCurrentPlatform()
            ->where(fn ($query) => $query->whereNull('content_status')->orWhere('content_status', 'published'));

        // Curated movie and TV show slides run for three days; after that the
        // hero fills with the newest and trending titles (shared with web/mobile).
        $heroBadges = ['curated' => 'Featured', 'latest' => 'New on NaraBox', 'trending' => 'Trending Now'];
        $hero = app(\App\Services\HeroFeedService::class)
            ->entries(\App\Services\HeroFeedService::SIZE, ['genres', 'vj', 'mediaLibrary', 'originCountry', 'productionCompanies', 'catalogCollections'])
            ->map(function (array $entry) use ($heroBadges) {
                $card = $entry['content'] instanceof TVShow
                    ? $this->formatTvShowCard($entry['content'])
                    : $this->formatMovieCard($entry['content'], true);

                return array_merge($card, [
                    'badge' => $heroBadges[$entry['source']],
                    'hero_source' => $entry['source'],
                    'featured_until' => $entry['slide']?->expires_at?->toIso8601String(),
                ]);
            })
            ->all();

        $rails = [];

        if ($user) {
            $continueWatching = WatchHistory::query()
                ->where('user_id', $user->id)
                ->with([
                    'media' => fn ($query) => $query->withoutGlobalScopes()->with(['genres:id,name', 'vj:id,name']),
                    'tvShow' => fn ($query) => $query->withoutGlobalScopes()->with(['genres:id,name', 'vj:id,name']),
                    'episode.season.tvShow' => fn ($query) => $query->withoutGlobalScopes(),
                ])
                ->orderByDesc('last_watched_at')
                ->limit(15)
                ->get()
                ->map(fn (WatchHistory $history) => $this->formatWatchHistoryCard($history))
                ->filter()
                ->values()
                ->all();

            if ($continueWatching !== []) {
                $rails[] = [
                    'id' => 'continue-watching',
                    'title' => 'Continue Watching',
                    'layout' => 'landscape',
                    'items' => $continueWatching,
                ];
            }

            if ($because = $this->becauseYouWatchedRail($user)) {
                $rails[] = $because;
            }

            if ($yourShows = $this->yourShowsUpdatedRail($user, $visibleHomeMedia)) {
                $rails[] = $yourShows;
            }
        }

        if ($updated = $this->newEpisodesRail($visibleHomeMedia)) {
            $rails[] = $updated;
        }

        $liveNow = LiveStream::query()
            ->where('is_active', true)
            ->where('is_live', true)
            ->orderBy('order')
            ->limit(10)
            ->get()
            ->map(fn (LiveStream $stream) => $this->formatLiveStreamCard($stream))
            ->all();

        if ($liveNow !== []) {
            $rails[] = [
                'id' => 'live-now',
                'title' => 'Live Now',
                'layout' => 'landscape',
                'items' => $liveNow,
            ];
        }

        $rails[] = [
            'id' => 'trending-movies',
            'title' => 'Trending Movies',
            'layout' => 'poster',
            'items' => Movie::query()
                ->where('is_active', true)
                ->visibleOnCurrentPlatform()
                ->where(function ($query) {
                    $query->whereNull('content_status')
                        ->orWhere('content_status', 'published');
                })
                ->with(['genres', 'vj', 'mediaLibrary', 'originCountry', 'productionCompanies', 'catalogCollections'])
                ->orderByDesc('trending_score')
                ->orderByRaw('(views_count + manual_views) DESC')
                ->limit(16)
                ->get()
                ->map(fn (Movie $movie) => $this->formatMovieCard($movie))
                ->all(),
        ];

        $rails[] = [
            'id' => 'series-spotlight',
            'title' => 'Series Spotlight',
            'layout' => 'poster',
            'items' => TVShow::query()
                ->where('is_active', true)
                ->visibleOnCurrentPlatform()
                ->where(function ($query) {
                    $query->whereNull('content_status')
                        ->orWhere('content_status', 'published');
                })
                ->with(['genres', 'vj', 'mediaLibrary', 'originCountry', 'productionCompanies', 'catalogCollections'])
                ->orderByDesc('trending_score')
                ->orderByRaw('(views_count + manual_views) DESC')
                ->limit(16)
                ->get()
                ->map(fn (TVShow $show) => $this->formatTvShowCard($show))
                ->all(),
        ];

        $rails[] = [
            'id' => 'vj-dub-highlights',
            'title' => 'Translated by VJs',
            'layout' => 'poster',
            'items' => Movie::query()
                ->where('is_active', true)
                ->visibleOnCurrentPlatform()
                ->where(fn ($query) => $query->whereNull('content_status')->orWhere('content_status', 'published'))
                ->whereHas('vj')
                ->with(['genres', 'vj', 'mediaLibrary', 'originCountry', 'productionCompanies', 'catalogCollections'])
                ->orderByDesc('trending_score')
                ->limit(16)
                ->get()
                ->map(fn (Movie $movie) => $this->formatMovieCard($movie))
                ->all(),
        ];

        $rails[] = [
            'id' => 'free-to-watch',
            'title' => 'Free To Watch',
            'layout' => 'poster',
            'items' => collect(Movie::query()
                ->where('is_active', true)
                ->visibleOnCurrentPlatform()
                ->where(fn ($query) => $query->whereNull('content_status')->orWhere('content_status', 'published'))
                ->where('is_free', true)
                ->with(['genres', 'vj', 'mediaLibrary', 'originCountry', 'productionCompanies', 'catalogCollections'])
                ->orderByDesc('trending_score')
                ->limit(8)
                ->get()
                ->map(fn (Movie $movie) => $this->formatMovieCard($movie)))
                ->merge(TVShow::query()
                    ->where('is_active', true)
                    ->visibleOnCurrentPlatform()
                    ->where(fn ($query) => $query->whereNull('content_status')->orWhere('content_status', 'published'))
                    ->where('is_free', true)
                    ->with(['genres', 'vj', 'mediaLibrary', 'originCountry', 'productionCompanies', 'catalogCollections'])
                    ->orderByDesc('trending_score')
                    ->limit(8)
                    ->get()
                    ->map(fn (TVShow $show) => $this->formatTvShowCard($show)))
                ->take(16)
                ->values()
                ->all(),
        ];

        // Discovery rails: genre spotlights and VJ collections, rotated daily so
        // the whole catalogue (not only the most-viewed titles) gets seen.
        foreach ($this->discoveryRails($user, $visibleHomeMedia) as $index => $rail) {
            // Interleave after the fixed rails for variety.
            array_splice($rails, min(count($rails), 3 + $index * 2), 0, [$rail]);
        }

        $hero = $this->withFreshness($hero);
        $rails = array_map(fn (array $rail) => ['items' => $this->withFreshness($rail['items'])] + $rail, $rails);

        return response()->json([
            'data' => [
                'meta' => [
                    'authenticated' => (bool) $user,
                    'user' => $user ? $this->formatUser($user) : null,
                    'generated_at' => now()->toIso8601String(),
                    // Older clients ignore this; newer clients can safely use these
                    // public rails for a shared-screen Ambient selection.
                    'ambient_published_rails' => true,
                ],
                'hero' => $hero,
                'rails' => array_values(array_filter($rails, fn (array $rail) => ! empty($rail['items']))),
                'subscription_plans' => SubscriptionPlan::query()
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->get()
                    ->map(fn (SubscriptionPlan $plan) => [
                        'id' => $plan->id,
                        'name' => $plan->name,
                        'slug' => $plan->slug,
                        'description' => $plan->description,
                        'duration_days' => $plan->duration_days,
                        'price' => (float) $plan->price,
                    ])->all(),
            ],
        ]);
    }

    /**
     * Rows for the TV Movies and TV Shows pages: a trending spotlight, then
     * fresh, top-rated and free rows interleaved with genre spotlights and VJ
     * collections (the viewer's favourites first). Genre/VJ samples rotate
     * daily so the whole catalogue gets seen; one translation per film per row.
     */
    public function catalog(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::guard('sanctum')->user();
        $type = $request->query('type') === 'tv_show' ? 'tv_show' : 'movie';
        $recommendations = app(RecommendationService::class);
        $favoriteGenres = $recommendations->favoriteGenreIds($user, 6);
        $favoriteVjs = collect($recommendations->discoverySignals($user)['favorite_vjs'] ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all();
        $seed = (int) now()->format('Ymd');

        $cacheKey = 'tv-catalog:v1:'.$type.':'.app(\App\Services\CatalogVisibilityService::class)->cacheDimension()
            .':'.$seed.':'.md5(json_encode([$favoriteGenres, $favoriteVjs]));

        $data = \Illuminate\Support\Facades\Cache::remember($cacheKey, now()->addMinutes(15), fn () => $this->buildCatalog($type, $favoriteGenres, $favoriteVjs, $seed));

        return response()->json(['data' => $data]);
    }

    /**
     * @param  array<int, int>  $favoriteGenres
     * @param  array<int, int>  $favoriteVjs
     */
    private function buildCatalog(string $type, array $favoriteGenres, array $favoriteVjs, int $seed): array
    {
        $isShow = $type === 'tv_show';
        $with = ['genres', 'vj', 'mediaLibrary', 'originCountry', 'productionCompanies', 'catalogCollections'];
        $table = $isShow ? 'tv_shows' : 'movies';
        $base = function () use ($isShow, $table) {
            $query = ($isShow ? TVShow::query() : Movie::query())
                ->where("{$table}.is_active", true)
                ->visibleOnCurrentPlatform()
                ->where(fn ($query) => $query->whereNull("{$table}.content_status")->orWhere("{$table}.content_status", 'published'));
            if (! $isShow) {
                // Legacy series mirror rows live in the movies table; they belong on TV Shows.
                $query->where(fn ($query) => $query->whereNull('movies.media_type')->orWhereRaw("UPPER(movies.media_type) NOT IN ('SERIES', 'TV_SHOW', 'TVSHOW')"));
            }

            return $query;
        };
        $cards = function ($query, int $limit = 16, bool $oneTranslation = true) use ($with, $isShow) {
            $seen = [];

            return $query->with($with)->limit($limit * 2)->get()->toBase()
                ->filter(function ($title) use (&$seen, $oneTranslation) {
                    if (! $oneTranslation) {
                        return true;
                    }
                    $key = \App\Support\CatalogTitleKey::base($title->title);
                    if ($key === '' || isset($seen[$key])) {
                        return $key === '';
                    }
                    $seen[$key] = true;

                    return true;
                })
                ->take($limit)
                ->map(fn ($title) => $isShow ? $this->formatTvShowCard($title) : $this->formatMovieCard($title))
                ->values()
                ->all();
        };
        $noun = $isShow ? 'Series' : 'Movies';
        $popular = fn ($query) => $query->orderByDesc('trending_score')->orderByRaw('(views_count + manual_views) DESC');

        $spotlight = $cards($popular($base()->whereNotNull("{$table}.backdrop")->where("{$table}.backdrop", '!=', '')), 10);

        $fixed = [];
        if ($isShow) {
            // Shows that gained watchable episodes in the last two weeks (new
            // seasons included), most recent first; badges say what is new.
            $updatedIds = app(\App\Services\Catalog\ShowFreshness::class)->recentlyUpdatedIds(40);
            $fixed[] = ['id' => 'new-episodes', 'title' => 'New Episodes & Seasons', 'kind' => 'fresh', 'items' => $updatedIds === [] ? [] : $cards(
                $base()->whereIn('tv_shows.id', $updatedIds)->orderByRaw('FIELD(tv_shows.id, '.implode(',', $updatedIds).')'),
                16,
                false,
            )];
        }
        $fixed[] = ['id' => 'new-arrivals', 'title' => 'New on NaraBox', 'kind' => 'fresh', 'items' => $cards($base()->latest("{$table}.created_at")->latest("{$table}.id"))];
        $fixed[] = ['id' => 'latest-releases', 'title' => 'Latest Releases', 'kind' => 'fresh', 'items' => $cards(
            $base()->whereNotNull("{$table}.release_date")->where("{$table}.release_date", '<=', now())->orderByDesc("{$table}.release_date"),
        )];
        $fixed[] = ['id' => 'top-rated', 'title' => 'Top Rated '.$noun, 'kind' => 'quality', 'items' => $cards(
            $base()->where("{$table}.rating", '>=', 7)->orderByDesc("{$table}.rating")->orderByDesc("{$table}.vote_count"),
        )];
        $fixed[] = ['id' => 'free', 'title' => 'Free '.$noun, 'kind' => 'free', 'items' => $cards($popular($base()->where("{$table}.is_free", true)))];
        if ($isShow) {
            $fixed[] = ['id' => 'complete-series', 'title' => 'Complete Series to Binge', 'kind' => 'quality', 'items' => $cards(
                $base()->whereIn('tv_shows.status', ['Ended', 'Canceled'])->orderByRaw('RAND(?)', [$seed]),
            )];
        }
        $fixed[] = ['id' => 'hidden-gems', 'title' => 'Hidden Gems', 'kind' => 'discovery', 'items' => $cards(
            $base()->where("{$table}.rating", '>=', 6.5)->orderByRaw('RAND(?)', [$seed + 7]),
        )];
        $fixed[] = ['id' => 'throwback', 'title' => $isShow ? 'Classic Series' : 'Throwback Classics', 'kind' => 'discovery', 'items' => $cards(
            $base()->whereNotNull("{$table}.release_date")->where("{$table}.release_date", '<', now()->subYears(15))->orderByRaw('RAND(?)', [$seed + 11]),
        )];

        // Genres: favourites first, then the largest genres for this type.
        $relation = $isShow ? 'tvShows' : 'movies';
        $genreIds = array_values(array_unique(array_merge($favoriteGenres, Genre::query()
            ->withCount([$relation => fn ($query) => $query->where("{$table}.is_active", true)])
            ->orderByDesc(\Illuminate\Support\Str::snake($relation).'_count')
            ->limit(10)
            ->pluck('id')
            ->all())));
        $genres = Genre::query()->whereIn('id', $genreIds)->get()->keyBy('id');
        $genreRails = [];
        foreach ($genreIds as $genreId) {
            if (count($genreRails) >= 6 || ! ($genre = $genres->get($genreId))) {
                continue;
            }
            $items = $cards($base()->whereHas('genres', fn ($query) => $query->where('genres.id', $genre->id))->orderByRaw('RAND(?)', [$seed + (int) $genre->id]));
            if (count($items) >= 4) {
                $genreRails[] = [
                    'id' => 'genre-'.($genre->slug ?: $genre->id),
                    'title' => in_array((int) $genre->id, $favoriteGenres, true) ? 'Because you like '.$genre->name : $genre->name.' '.$noun,
                    'kind' => 'genre',
                    'genre_id' => $genre->id,
                    'items' => $items,
                ];
            }
        }

        // VJs: favourites first, then the most prolific translators for this type.
        $vjIds = array_values(array_unique(array_merge($favoriteVjs, VJ::query()
            ->where('is_active', true)
            ->withCount([$relation => fn ($query) => $query->where("{$table}.is_active", true)])
            ->orderByDesc(\Illuminate\Support\Str::snake($relation).'_count')
            ->limit(8)
            ->pluck('id')
            ->all())));
        $vjs = VJ::query()->whereIn('id', $vjIds)->get()->keyBy('id');
        $vjRails = [];
        foreach ($vjIds as $vjId) {
            if (count($vjRails) >= 4 || ! ($vj = $vjs->get($vjId))) {
                continue;
            }
            $items = $cards($base()->where("{$table}.vj_id", $vj->id)->orderByRaw('RAND(?)', [$seed + 1000 + (int) $vj->id]), 16, false);
            if (count($items) >= 4) {
                $name = preg_match('/^vj\b/i', $vj->name) ? $vj->name : 'VJ '.$vj->name;
                $vjRails[] = [
                    'id' => 'vj-'.$vj->id,
                    'title' => (in_array((int) $vj->id, $favoriteVjs, true) ? 'More from ' : 'Translated by ').$name,
                    'kind' => 'vj',
                    'vj_id' => $vj->id,
                    'items' => $items,
                ];
            }
        }

        // Fixed rows lead; genre and VJ rows are woven in after the first two.
        $rails = array_slice($fixed, 0, 2);
        $rest = array_slice($fixed, 2);
        for ($i = 0; $i < max(count($genreRails), count($vjRails), count($rest)); $i++) {
            foreach ([$genreRails[$i] ?? null, $vjRails[$i] ?? null, $rest[$i] ?? null] as $rail) {
                if ($rail) {
                    $rails[] = $rail;
                }
            }
        }

        $spotlight = $this->withFreshness($spotlight);
        $rails = array_map(fn (array $rail) => ['items' => $this->withFreshness($rail['items'])] + $rail, $rails);

        return [
            'type' => $type,
            'spotlight' => $spotlight,
            'rails' => array_values(array_filter(
                array_map(fn (array $rail) => $rail + ['layout' => 'poster'], $rails),
                fn (array $rail) => count($rail['items']) > 0,
            )),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function createCheckoutSession(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'type' => 'required|in:RENT,BUY,SUBSCRIPTION',
            'media_id' => 'required_if:type,RENT,BUY|integer',
            'media_type' => 'required_if:type,RENT,BUY|in:MOVIE,TV_SHOW',
            'subscription_plan_id' => 'required_if:type,SUBSCRIPTION|exists:subscription_plans,id',
            'device_id' => 'nullable|string|max:255',
            'device_name' => 'nullable|string|max:255',
            'platform' => 'nullable|string|max:64',
            'app_version' => 'nullable|string|max:64',
        ]);

        [$title, $amount] = $this->resolveCheckoutTarget($validated);
        $device = $this->resolveDeviceFromPayload($request, $validated, $user);

        $session = TvCheckoutSession::create([
            'user_id' => $user->id,
            'tv_device_id' => $device?->id,
            'uuid' => (string) Str::ulid(),
            'status' => TvCheckoutSession::STATUS_PENDING,
            'type' => $validated['type'],
            'media_type' => $validated['media_type'] ?? null,
            'media_id' => $validated['media_id'] ?? null,
            'subscription_plan_id' => $validated['subscription_plan_id'] ?? null,
            'title' => $title,
            'amount' => $amount,
            'expires_at' => now()->addMinutes(30),
            'meta' => [
                'origin' => 'tv_app',
            ],
        ]);

        return response()->json([
            'data' => $this->formatCheckoutSession($session, true),
        ]);
    }

    public function showCheckoutSession(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $session = TvCheckoutSession::query()
            ->with(['subscriptionPlan', 'device'])
            ->where('uuid', $uuid)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $session->update(['last_viewed_at' => now()]);
        $this->syncCheckoutSessionStatus($session);

        return response()->json([
            'data' => $this->formatCheckoutSession($session->fresh(['subscriptionPlan', 'device']), true),
        ]);
    }

    public function attachCheckoutTransaction(Request $request, string $uuid): JsonResponse
    {
        $validated = $request->validate([
            'transaction_ref' => 'required|string|max:255',
        ]);

        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $session = TvCheckoutSession::query()
            ->with(['subscriptionPlan', 'device'])
            ->where('uuid', $uuid)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $transaction = PaymentTransaction::query()
            ->where('user_id', $user->id)
            ->where('transaction_ref', $validated['transaction_ref'])
            ->firstOrFail();

        if ($transaction->type !== $session->type) {
            return response()->json([
                'error' => 'This payment does not match the checkout session.',
            ], 422);
        }

        $session->update([
            'transaction_ref' => $transaction->transaction_ref,
            'amount' => $transaction->amount,
            'status' => $transaction->status === 'SUCCESS'
                ? TvCheckoutSession::STATUS_COMPLETED
                : ($transaction->status === 'FAILED' ? TvCheckoutSession::STATUS_FAILED : TvCheckoutSession::STATUS_PENDING_PAYMENT),
        ]);

        $this->syncCheckoutSessionStatus($session);

        return response()->json([
            'data' => $this->formatCheckoutSession($session->fresh(['subscriptionPlan', 'device']), true),
        ]);
    }

    private function resolveDeviceFromPayload(Request $request, array $payload, ?User $user): ?TvDevice
    {
        $deviceIdentifier = trim((string) ($payload['device_id'] ?? $request->header('X-TV-Device-ID') ?? ''));
        if ($deviceIdentifier === '') {
            return null;
        }

        if (! $user) return null;
        $session = app(\App\Services\AccountDeviceService::class)->current($request, $user);
        return $session?->device;
    }

    private function touchExistingDevice(Request $request, ?User $user): void
    {
        if ($user) app(\App\Services\AccountDeviceService::class)->current($request, $user);
    }

    private function generateUniqueUserCode(): string
    {
        do {
            $code = Str::upper(Str::random(6));
        } while (TvDeviceCode::query()->where('user_code', $code)->exists());

        return $code;
    }

    private function resolveCheckoutTarget(array $validated): array
    {
        if ($validated['type'] === 'SUBSCRIPTION') {
            $plan = SubscriptionPlan::query()->findOrFail($validated['subscription_plan_id']);

            return [$plan->name.' Subscription', (float) $plan->price];
        }

        $model = $validated['media_type'] === 'MOVIE'
            ? Movie::query()->findOrFail($validated['media_id'])
            : TVShow::query()->findOrFail($validated['media_id']);

        $amount = $validated['type'] === 'RENT'
            ? (float) ($model->price_rent ?? 0)
            : (float) ($model->price_buy ?? 0);

        if ($amount <= 0) {
            abort(422, 'This content does not support the selected payment action.');
        }

        return [$model->title, $amount];
    }

    private function syncCheckoutSessionStatus(TvCheckoutSession $session): void
    {
        $user = $session->user()->first();
        if (! $user) {
            return;
        }

        $status = $session->status;
        $accessGranted = $this->checkoutSessionHasAccess($session, $user);
        $transaction = null;

        if ($accessGranted) {
            $status = TvCheckoutSession::STATUS_COMPLETED;
        }

        if ($session->transaction_ref) {
            $transaction = PaymentTransaction::query()
                ->with(['payment', 'paymentGateway', 'transactionable', 'subscriptionPlan', 'user'])
                ->where('user_id', $user->id)
                ->where('transaction_ref', $session->transaction_ref)
                ->first();

            if ($transaction) {
                if ($transaction->status === 'SUCCESS' && ! $accessGranted) {
                    try {
                        PaymentApprovalService::approveTransaction($transaction);
                        $accessGranted = $this->checkoutSessionHasAccess($session, $user);
                    } catch (\Throwable $exception) {
                        Log::warning('tv_checkout.access_repair_failed', [
                            'session_id' => $session->id,
                            'transaction_ref' => $transaction->transaction_ref,
                            'error' => $exception->getMessage(),
                        ]);
                    }
                }

                if ($accessGranted) {
                    $status = TvCheckoutSession::STATUS_COMPLETED;
                } elseif (in_array($transaction->status, ['FAILED', 'CANCELLED', 'EXPIRED'], true)) {
                    $status = TvCheckoutSession::STATUS_FAILED;
                } elseif (in_array($transaction->status, ['PENDING', 'SUCCESS'], true)) {
                    $status = TvCheckoutSession::STATUS_PENDING_PAYMENT;
                }
            }
        }

        if (
            ! $transaction
            && ! $accessGranted
            && $session->expires_at?->isPast()
            && $session->status !== TvCheckoutSession::STATUS_COMPLETED
        ) {
            $status = TvCheckoutSession::STATUS_EXPIRED;
        }

        $updates = ['status' => $status];
        if ($status === TvCheckoutSession::STATUS_COMPLETED && ! $session->completed_at) {
            $updates['completed_at'] = now();
        }

        $session->update($updates);
    }

    private function checkoutSessionHasAccess(TvCheckoutSession $session, User $user): bool
    {
        if ($session->type === 'SUBSCRIPTION') {
            return UserSubscription::query()
                ->where('user_id', $user->id)
                ->where('status', 'ACTIVE')
                ->where('expires_at', '>', now())
                ->exists();
        }

        if ($session->media_type !== 'MOVIE' && $session->media_type !== 'TV_SHOW') {
            return false;
        }

        $modelClass = $session->media_type === 'MOVIE' ? Movie::class : TVShow::class;

        if ($session->type === 'BUY') {
            return UserPurchase::query()
                ->where('user_id', $user->id)
                ->where('purchasable_type', $modelClass)
                ->where('purchasable_id', $session->media_id)
                ->exists();
        }

        if ($session->type === 'RENT') {
            return UserRental::query()
                ->where('user_id', $user->id)
                ->where('rentable_type', $modelClass)
                ->where('rentable_id', $session->media_id)
                ->where('is_active', true)
                ->where('expires_at', '>', now())
                ->exists();
        }

        return false;
    }

    private function formatCheckoutSession(TvCheckoutSession $session, bool $withUrls = false): array
    {
        $checkoutPath = '/tv/checkout/'.$session->uuid;
        $checkoutUrl = $this->frontendUrls->url($checkoutPath);
        $transaction = $session->transaction_ref
            ? PaymentTransaction::query()
                ->where('user_id', $session->user_id)
                ->where('transaction_ref', $session->transaction_ref)
                ->first()
            : null;
        $accessGranted = $session->user
            ? $this->checkoutSessionHasAccess($session, $session->user)
            : false;

        return [
            'id' => $session->uuid,
            'status' => $session->status,
            'payment_status' => $transaction?->status,
            'access_granted' => $accessGranted,
            'next_poll_seconds' => $session->status === TvCheckoutSession::STATUS_PENDING_PAYMENT ? 3 : 5,
            'failure_reason' => $transaction?->failure_reason,
            'type' => $session->type,
            'title' => $session->title,
            'amount' => $session->amount !== null ? (float) $session->amount : null,
            'transaction_ref' => $session->transaction_ref,
            'expires_at' => $session->expires_at?->toIso8601String(),
            'completed_at' => $session->completed_at?->toIso8601String(),
            'device' => $this->formatDevice($session->device),
            'subscription_plan' => $session->subscriptionPlan ? [
                'id' => $session->subscriptionPlan->id,
                'name' => $session->subscriptionPlan->name,
                'price' => (float) $session->subscriptionPlan->price,
            ] : null,
            'content' => $session->media_id ? [
                'media_id' => $session->media_id,
                'media_type' => $session->media_type,
            ] : null,
            'checkout_path' => $checkoutPath,
            'checkout_url' => $withUrls ? $checkoutUrl : null,
        ];
    }

    private function formatUser(User $user): array
    {
        $entitlement = app(\App\Services\SubscriptionEntitlementService::class)->resolve($user);

        $pendingSubscription = PaymentTransaction::query()
            ->where('user_id', $user->id)
            ->where('type', 'SUBSCRIPTION')
            ->where('status', 'PENDING')
            ->with('subscriptionPlan')
            ->latest()
            ->first();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar' => $this->imageUrl($user->avatar),
            'plan' => $entitlement['plan_name'],
            // A pending payment never hides valid purchased viewing access.
            'planStatus' => $entitlement['effective_status'],
            'renewalDate' => $entitlement['expires_at'] ? now()->parse($entitlement['expires_at'])->format('Y-m-d') : null,
            'entitlement' => collect($entitlement)->except('subscription')->all(),
            'emailVerified' => (bool) $user->email_verified_at,
        ];
    }

    private function formatDevice(?TvDevice $device): ?array
    {
        if (! $device) {
            return null;
        }

        return [
            'id' => $device->device_identifier,
            'name' => $device->name,
            'platform' => $device->platform,
            'app_version' => $device->app_version,
            'activated_at' => $device->activated_at?->toIso8601String(),
            'last_seen_at' => $device->last_seen_at?->toIso8601String(),
        ];
    }

    /**
     * "Because you watched X": titles similar to the viewer's most recent title,
     * minus everything they have already started.
     *
     * @return array<string, mixed>|null
     */
    private function becauseYouWatchedRail(User $user): ?array
    {
        $recent = WatchHistory::query()
            ->where('user_id', $user->id)
            ->orderByDesc('last_watched_at')
            ->limit(6)
            ->get(['id', 'media_id', 'media_type', 'episode_id']);
        if ($recent->isEmpty()) {
            return null;
        }

        $watched = [];
        foreach ($recent as $history) {
            // Show rows keep the show id in media_id (see WatchHistory::tvShow()).
            $watched[($history->media_type === 'TV_SHOW' ? 'show:' : 'movie:').$history->media_id] = true;
        }

        $similar = app(\App\Services\SimilarTitlesService::class);
        foreach ($recent as $history) {
            $source = $history->media_type === 'TV_SHOW'
                ? TVShow::query()->where('is_active', true)->find($history->media_id)
                : Movie::query()->where('is_active', true)->find($history->media_id);
            if (! $source) {
                continue;
            }

            $titles = ($source instanceof TVShow ? $similar->forTvShow($source, 18) : $similar->forMovie($source, 18))
                ->reject(fn ($title) => isset($watched[($title instanceof TVShow ? 'show:' : 'movie:').$title->id]))
                ->values();
            if ($titles->count() < 4) {
                continue;
            }

            $titles->each(fn ($title) => $title->loadMissing(['genres', 'vj', 'mediaLibrary', 'originCountry', 'productionCompanies', 'catalogCollections']));

            return [
                'id' => 'because-you-watched',
                'title' => 'Because you watched '.\App\Support\CatalogTitleKey::display($source->title),
                'layout' => 'poster',
                'kind' => 'personal',
                'items' => $titles->take(16)
                    ->map(fn ($title) => $title instanceof TVShow ? $this->formatTvShowCard($title) : $this->formatMovieCard($title))
                    ->values()
                    ->all(),
            ];
        }

        return null;
    }

    /**
     * Up to four genre spotlights (the viewer's favourite genres first, then the
     * largest genres) and three VJ collections (the viewer's VJs first, then the
     * most prolific). Each rail is a daily-rotating sample, so older titles
     * resurface instead of the same most-viewed titles every day.
     *
     * @return array<int, array<string, mixed>>
     */
    private function discoveryRails(?User $user, callable $visibleHomeMedia): array
    {
        $seed = (int) now()->format('Ymd');
        $with = ['genres', 'vj', 'mediaLibrary', 'originCountry', 'productionCompanies', 'catalogCollections'];
        $recommendations = app(RecommendationService::class);

        $favoriteGenres = $recommendations->favoriteGenreIds($user, 4);
        $genreIds = $favoriteGenres;
        if (count($genreIds) < 4) {
            $genreIds = array_values(array_unique(array_merge($genreIds, Genre::query()
                ->withCount(['movies' => fn ($query) => $visibleHomeMedia($query)])
                ->orderByDesc('movies_count')
                ->limit(8)
                ->pluck('id')
                ->all())));
        }
        $genres = Genre::query()->whereIn('id', array_slice($genreIds, 0, 4))->get()->keyBy('id');

        $genreRails = [];
        foreach (array_slice($genreIds, 0, 4) as $genreId) {
            $genre = $genres->get($genreId);
            if (! $genre) {
                continue;
            }
            $inGenre = fn ($query) => $query->where('genres.id', $genre->id);
            $items = Movie::query()
                ->tap($visibleHomeMedia)
                ->where('media_type', 'MOVIE')
                ->whereHas('genres', $inGenre)
                ->with($with)
                ->orderByRaw('RAND(?)', [$seed + (int) $genre->id])
                ->limit(12)
                ->get()
                ->toBase()
                ->map(fn (Movie $movie) => $this->formatMovieCard($movie))
                ->merge(TVShow::query()
                    ->tap($visibleHomeMedia)
                    ->whereHas('genres', $inGenre)
                    ->with($with)
                    ->orderByRaw('RAND(?)', [$seed + (int) $genre->id])
                    ->limit(6)
                    ->get()
                    ->map(fn (TVShow $show) => $this->formatTvShowCard($show)))
                ->shuffle($seed + (int) $genre->id)
                ->take(16)
                ->values()
                ->all();
            if (count($items) >= 4) {
                $genreRails[] = [
                    'id' => 'genre-'.($genre->slug ?: $genre->id),
                    'title' => in_array($genre->id, $favoriteGenres, true)
                        ? 'Because you like '.$genre->name
                        : $genre->name.' Spotlight',
                    'layout' => 'poster',
                    'kind' => 'genre',
                    'genre_id' => $genre->id,
                    'items' => $items,
                ];
            }
        }

        $favoriteVjs = collect($recommendations->discoverySignals($user)['favorite_vjs'] ?? [])->pluck('id')->all();
        $vjIds = array_values(array_unique(array_merge($favoriteVjs, VJ::query()
            ->where('is_active', true)
            ->withCount(['movies' => fn ($query) => $visibleHomeMedia($query)])
            ->orderByDesc('movies_count')
            ->limit(6)
            ->pluck('id')
            ->all())));
        $vjs = VJ::query()->whereIn('id', array_slice($vjIds, 0, 3))->get()->keyBy('id');

        $vjRails = [];
        foreach (array_slice($vjIds, 0, 3) as $vjId) {
            $vj = $vjs->get($vjId);
            if (! $vj) {
                continue;
            }
            $items = Movie::query()
                ->tap($visibleHomeMedia)
                ->where('vj_id', $vj->id)
                ->with($with)
                ->orderByRaw('RAND(?)', [$seed + 1000 + (int) $vj->id])
                ->limit(12)
                ->get()
                ->toBase()
                ->map(fn (Movie $movie) => $this->formatMovieCard($movie))
                ->merge(TVShow::query()
                    ->tap($visibleHomeMedia)
                    ->where('vj_id', $vj->id)
                    ->with($with)
                    ->orderByRaw('RAND(?)', [$seed + 1000 + (int) $vj->id])
                    ->limit(6)
                    ->get()
                    ->map(fn (TVShow $show) => $this->formatTvShowCard($show)))
                ->take(16)
                ->values()
                ->all();
            if (count($items) >= 4) {
                $vjRails[] = [
                    'id' => 'vj-'.$vj->id,
                    'title' => 'More from '.(preg_match('/^vj\b/i', $vj->name) ? $vj->name : 'VJ '.$vj->name),
                    'layout' => 'poster',
                    'kind' => 'vj',
                    'vj_id' => $vj->id,
                    'items' => $items,
                ];
            }
        }

        // Alternate genre and VJ rails.
        $rails = [];
        for ($i = 0; $i < max(count($genreRails), count($vjRails)); $i++) {
            if (isset($genreRails[$i])) {
                $rails[] = $genreRails[$i];
            }
            if (isset($vjRails[$i])) {
                $rails[] = $vjRails[$i];
            }
        }

        return $rails;
    }

    /**
     * Show cards (and in-progress shows) say what is new: "New Season 2",
     * "3 New Episodes". Loaded for every card in one batch.
     *
     * @param  array<int, array<string, mixed>>  $cards
     * @return array<int, array<string, mixed>>
     */
    private function withFreshness(array $cards): array
    {
        $showId = static function (array $card): ?int {
            if (($card['type'] ?? null) === 'tv_show') {
                return isset($card['entity_id']) ? (int) $card['entity_id'] : null;
            }
            if (($card['type'] ?? null) === 'continue_watching' && ($card['media_type'] ?? null) === 'TV_SHOW') {
                return isset($card['media_id']) ? (int) $card['media_id'] : null;
            }

            return null;
        };
        $freshness = app(\App\Services\Catalog\ShowFreshness::class);
        $freshness->prime(array_filter(array_map($showId, $cards)));

        return array_map(function (array $card) use ($showId, $freshness) {
            $id = $showId($card);
            if ($id !== null) {
                $card['freshness'] = $freshness->for($id);
            }

            return $card;
        }, $cards);
    }

    /** Series that gained episodes in the last two weeks. */
    private function newEpisodesRail(callable $visibleHomeMedia): ?array
    {
        $ids = app(\App\Services\Catalog\ShowFreshness::class)->recentlyUpdatedIds(24);
        if ($ids === []) {
            return null;
        }
        $items = $visibleHomeMedia(TVShow::query())
            ->whereIn('id', $ids)
            ->with(['genres', 'vj', 'mediaLibrary', 'originCountry', 'productionCompanies', 'catalogCollections'])
            ->orderByRaw('FIELD(id, '.implode(',', $ids).')')
            ->limit(16)
            ->get()
            ->map(fn (TVShow $show) => $this->formatTvShowCard($show))
            ->all();

        return $items === [] ? null : [
            'id' => 'new-episodes',
            'title' => 'New Episodes & Seasons',
            'kind' => 'fresh',
            'layout' => 'poster',
            'items' => $items,
        ];
    }

    /** Shows this viewer has watched that gained episodes since: the update they care about most. */
    private function yourShowsUpdatedRail(User $user, callable $visibleHomeMedia): ?array
    {
        $watched = WatchHistory::query()
            ->where('user_id', $user->id)
            ->where('media_type', 'TV_SHOW')
            ->orderByDesc('last_watched_at')
            ->limit(60)
            ->pluck('media_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        $ids = app(\App\Services\Catalog\ShowFreshness::class)->recentlyUpdatedIds(16, $watched);
        if ($ids === []) {
            return null;
        }
        $items = $visibleHomeMedia(TVShow::query())
            ->whereIn('id', $ids)
            ->with(['genres', 'vj', 'mediaLibrary', 'originCountry', 'productionCompanies', 'catalogCollections'])
            ->orderByRaw('FIELD(id, '.implode(',', $ids).')')
            ->get()
            ->map(fn (TVShow $show) => $this->formatTvShowCard($show))
            ->all();

        return $items === [] ? null : [
            'id' => 'your-shows-updated',
            'title' => 'New Episodes of Your Shows',
            'kind' => 'personal',
            'layout' => 'poster',
            'items' => $items,
        ];
    }

    private function formatWatchHistoryCard(WatchHistory $history): ?array
    {
        $media = $history->media_type === 'TV_SHOW' ? $history->tvShow : $history->media;
        if (! $media) {
            return null;
        }
        if (! app(\App\Services\CatalogVisibilityService::class)->isVisible($media)) {
            return null;
        }

        $title = $media->title ?? 'Unknown';
        $subtitle = null;
        $route = '/watch/movie/'.$media->id;

        if ($history->episode && $history->episode->season && $history->episode->season->tvShow) {
            $title = $history->episode->season->tvShow->title;
            $subtitle = 'S'.$history->episode->season->number.' E'.$history->episode->number.' • '.($history->episode->title ?: 'Episode');
            $route = '/watch/tv-show/'.$history->episode->season->tvShow->id.'?episode='.$history->episode->id;
        }

        return [
            'id' => 'history-'.$history->id,
            'type' => 'continue_watching',
            'title' => $title,
            'subtitle' => $subtitle,
            'thumbnail' => $this->imageUrl($media->thumbnail ?? $history->episode?->thumbnail),
            'backdrop' => $this->imageUrl($media->backdrop ?? $media->thumbnail ?? $history->episode?->thumbnail),
            'vj_id' => $media->vj?->id,
            'vj_name' => $media->vj?->name,
            'description' => $history->episode?->description ?: $media->description,
            'genre' => $media->genres?->pluck('name')->values()->all() ?? [],
            'rating' => $media->rating ? (float) $media->rating : null,
            'logo' => \App\Services\CatalogMetadataPresenter::logoUrl($media->logo ?? null),
            'preview_url' => $media->preview_url ?? null,
            'release_year' => $media->release_date ? (int) $media->release_date->format('Y') : null,
            'certificate' => $media->certificate ?: null,
            'progress' => [
                'seconds' => $history->progress_seconds,
                'total_seconds' => $history->total_seconds,
                'percent' => $history->total_seconds > 0
                    ? (int) round(($history->progress_seconds / max($history->total_seconds, 1)) * 100)
                    : null,
            ],
            'route' => $route,
            'media_id' => $media->id,
            'media_type' => $history->episode_id ? 'TV_SHOW' : 'MOVIE',
            'episode_id' => $history->episode_id,
        ];
    }

    private function formatMovieCard(Movie $movie, bool $hero = false): array
    {
        $rawMediaType = strtoupper(str_replace('-', '_', (string) ($movie->media_type ?? 'MOVIE')));
        $isSeries = in_array($rawMediaType, ['TV_SHOW', 'TVSHOW', 'SERIES'], true);

        return array_merge([
            'id' => 'movie-'.$movie->id,
            'entity_id' => $movie->id,
            'type' => 'movie',
            'media_type' => $isSeries ? 'TV_SHOW' : 'MOVIE',
            'title' => $movie->title,
            'subtitle' => $movie->vj?->name ?: $movie->mediaLibrary?->name,
            'vj_id' => $movie->vj?->id,
            'vj_name' => $movie->vj?->name,
            'description' => $movie->description,
            'thumbnail' => $this->imageUrl($movie->thumbnail),
            'backdrop' => $this->imageUrl($movie->backdrop ?: $movie->thumbnail),
            'rating' => $movie->rating ? (float) $movie->rating : null,
            'genre' => $movie->genres?->pluck('name')->values()->all() ?? [],
            'access' => [
                'is_free' => (bool) $movie->is_free,
                'is_premium' => (bool) $movie->is_premium,
                'price_rent' => $movie->price_rent ? (float) $movie->price_rent : null,
                'price_buy' => $movie->price_buy ? (float) $movie->price_buy : null,
            ],
            'badge' => $hero
                ? 'Featured'
                : ($isSeries ? 'Series' : ($movie->is_free ? 'Free' : ($movie->is_premium ? 'Premium' : null))),
            'route' => '/movies/'.$movie->id,
            'watch_route' => $isSeries ? null : '/watch/movie/'.$movie->id,
        ], app(\App\Services\CatalogMetadataPresenter::class)->for($movie));
    }

    private function formatTvShowCard(TVShow $show): array
    {
        return array_merge([
            'id' => 'tv-show-'.$show->id,
            'entity_id' => $show->id,
            'type' => 'tv_show',
            'title' => $show->title,
            'subtitle' => $show->vj?->name ?: $show->mediaLibrary?->name,
            'vj_id' => $show->vj?->id,
            'vj_name' => $show->vj?->name,
            'description' => $show->description,
            'thumbnail' => $this->imageUrl($show->thumbnail),
            'backdrop' => $this->imageUrl($show->backdrop ?: $show->thumbnail),
            'rating' => $show->rating ? (float) $show->rating : null,
            'genre' => $show->genres?->pluck('name')->values()->all() ?? [],
            'access' => [
                'is_free' => (bool) $show->is_free,
                'is_premium' => (bool) $show->is_premium,
                'price_rent' => $show->price_rent ? (float) $show->price_rent : null,
                'price_buy' => $show->price_buy ? (float) $show->price_buy : null,
            ],
            'badge' => $show->is_free ? 'Free' : ($show->is_premium ? 'Premium' : 'Series'),
            'route' => '/shows/'.$show->id,
            'watch_route' => '/watch/tv-show/'.$show->id,
        ], app(\App\Services\CatalogMetadataPresenter::class)->for($show));
    }

    private function formatLiveStreamCard(LiveStream $stream): array
    {
        return [
            'id' => 'live-'.$stream->id,
            'entity_id' => $stream->id,
            'type' => 'live_stream',
            'title' => $stream->title,
            'subtitle' => $stream->platform,
            'description' => $stream->description,
            'thumbnail' => $this->imageUrl($stream->thumbnail),
            'backdrop' => $this->imageUrl($stream->thumbnail),
            'badge' => $stream->is_live ? 'LIVE' : 'Replay',
            'viewer_count' => $stream->viewer_count,
            'route' => '/live/'.$stream->id,
            'watch_route' => '/watch/live-stream/'.$stream->id,
        ];
    }

    private function formatArticleCard(Article $article): array
    {
        $summary = $this->articlePresenter->summary($article);

        return [
            'id' => 'article-'.$article->id,
            'entity_id' => $article->id,
            'type' => 'article',
            'title' => $summary['title'] ?? $article->title,
            'subtitle' => $summary['category']['name'] ?? $article->category,
            'description' => $summary['excerpt'] ?? $article->excerpt,
            'thumbnail' => $this->imageUrl($summary['image'] ?? $article->image),
            'backdrop' => $this->imageUrl($summary['image'] ?? $article->image),
            'badge' => $article->is_top_news ? 'Top Story' : ucfirst((string) ($article->post_type ?? 'news')),
            'route' => '/articles/'.$article->id,
        ];
    }

    private function imageUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return app(\App\Services\Storage\LaravelAssetUrlResolver::class)->publicUrl($path);
    }
}
