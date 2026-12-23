<?php

namespace App\Services;

use App\Models\Movie;
use App\Models\TVShow;
use App\Models\User;
use App\Models\WatchHistory;
use App\Models\VJ;
use App\Support\CatalogTitleKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Lightweight, content-based recommendations backed entirely by existing
 * catalogue and watch-history data. It deliberately avoids device-side
 * ranking, external lookups, and permanent per-user recommendation records.
 */
class RecommendationService
{
    public const TYPES = ['movie', 'tv_show', 'mixed'];

    private const DEFAULT_LIMIT = 12;

    private const MAX_LIMIT = 30;

    private const CANDIDATE_LIMIT = 120;

    /**
     * Candidate pool strata per content type. Ranking only the most-viewed
     * titles hid most of a 4,000+ title catalogue; these strata let new,
     * personally relevant and older titles compete on the same score.
     */
    private const POPULAR_POOL = 70;

    private const FRESH_POOL = 40;

    private const PERSONAL_POOL = 90;

    private const LONG_TAIL_POOL = 50;

    private const LONG_TAIL_AFTER_DAYS = 120;

    private const CACHE_TTL_SECONDS = 1_800;

    /** Personalised rows re-rank within a fresh window this often. */
    private const ROTATION_SECONDS = 10_800;

    private const MAX_PER_VJ = 3;

    private const MAX_PER_PRIMARY_GENRE = 4;

    /**
     * @return Collection<int, Movie|TVShow>
     */
    public function forUser(?User $user, string $type = 'mixed', int $limit = self::DEFAULT_LIMIT, bool $discovery = false): Collection
    {
        $type = in_array($type, self::TYPES, true) ? $type : 'mixed';
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $dimension = app(CatalogVisibilityService::class)->cacheDimension();
        $historyVersion = $user ? $this->historyVersion($user) : 'guest';
        $cacheKey = implode(':', [
            'discovery',
            'recommendations',
            'v2',
            $user?->id ?? 'guest',
            $historyVersion,
            $type,
            $limit,
            $dimension,
            $discovery ? 'discover' : 'standard',
            $user ? intdiv(time(), self::ROTATION_SECONDS) : 'static',
        ]);

        $resolve = fn (): Collection => $this->build($user, $type, $limit, $discovery);

        // Tests use recreated in-memory catalogues; caching hydrated models in
        // that environment can leak a previous test's records. Production gets
        // a bounded cache keyed by the latest watch-history mutation instead.
        if (app()->environment('testing')) {
            return $resolve();
        }

        /** @var Collection<int, Movie|TVShow> $recommendations */
        $recommendations = Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, $resolve);

        return $recommendations;
    }

    public function displayName(?User $user): ?string
    {
        $name = trim((string) ($user?->name ?? ''));
        if ($name === '' || str_contains($name, '@')) {
            return null;
        }

        $firstName = preg_split('/\s+/u', $name)[0] ?? '';

        // A real display name is safe to place in a shared living-room UI.
        // Never fall back to email, phone number, or an opaque account handle.
        if (! preg_match("/^[\\p{L}][\\p{L}'-]{0,39}$/u", $firstName)) {
            return null;
        }

        return $firstName;
    }

    /**
     * @return Collection<int, Movie|TVShow>
     */
    private function build(?User $user, string $type, int $limit, bool $discovery = false): Collection
    {
        $profile = $user ? $this->preferenceProfile($user) : $this->emptyProfile();
        $candidates = $this->candidatePool($type, $profile);
        $personalized = $profile['has_history'];

        $ranked = $candidates
            ->reject(fn (Model $candidate): bool => isset($profile['watched'][$this->contentKey($candidate)]))
            ->map(function (Movie|TVShow $candidate) use ($profile, $personalized, $discovery, $user): Movie|TVShow {
                $candidate->recommendation_score = $this->score($candidate, $profile, $personalized);
                if ($personalized) {
                    // Rotate every few hours so equally good titles take turns and the
                    // row feels alive across a day. Guest rails stay popularity-ordered.
                    $windowSeed = ($user?->id ?? 'guest').':'.intdiv(time(), self::ROTATION_SECONDS).':'.$this->contentKey($candidate);
                    $candidate->recommendation_score += (hexdec(substr(hash('sha256', $windowSeed), 0, 6)) / 0xffffff) * 0.6;
                }
                if ($discovery) {
                    // Stable within a cache window; varies within the bounded,
                    // published candidate pool without an expensive RAND() query.
                    $seed = ($user?->id ?? 'guest').':'.intdiv(time(), self::CACHE_TTL_SECONDS).':'.$this->contentKey($candidate);
                    $candidate->recommendation_score += (hexdec(substr(hash('sha256', $seed), 0, 6)) / 0xffffff) * ($personalized ? 0.5 : 2.0);
                }
                $candidate->recommendation_reason = $this->reason($candidate, $profile, $personalized);

                return $candidate;
            })
            ->sort(fn (Model $left, Model $right): int => $this->compare($left, $right))
            ->values();

        $selected = $this->diversify($ranked, $limit);
        if ($discovery && $type === 'mixed' && $limit >= 2 && $selected->count() >= 2) {
            foreach ([Movie::class, TVShow::class] as $class) {
                if ($selected->contains(fn ($item): bool => $item instanceof $class)) continue;
                $missing = $ranked->first(fn ($item): bool => $item instanceof $class);
                if ($missing) $selected->put($selected->count() - 1, $missing);
            }
        }
        return $selected->values();
    }

    /**
     * @return array{has_history: bool, watched: array<string, bool>, genres: array<int, float>, vjs: array<int, float>, languages: array<string, float>, categories: array<int, float>}
     */
    private function preferenceProfile(User $user): array
    {
        $history = WatchHistory::query()
            ->where('user_id', $user->id)
            ->orderByDesc('last_watched_at')
            ->limit(80)
            ->get();

        if ($history->isEmpty()) {
            return $this->emptyProfile();
        }

        $movieIds = $history->where('media_type', '!=', 'TV_SHOW')->pluck('media_id')->unique()->values();
        $showIds = $history->where('media_type', 'TV_SHOW')->pluck('media_id')->unique()->values();

        $movies = $movieIds->isEmpty()
            ? collect()
            : Movie::query()->whereIn('id', $movieIds)->with(['genres:id,name', 'vj:id', 'category:id'])->get();
        $shows = $showIds->isEmpty()
            ? collect()
            : TVShow::query()->whereIn('id', $showIds)->with(['genres:id,name', 'vj:id', 'category:id'])->get();
        $titles = $movies->concat($shows)->keyBy(fn (Model $title): string => $this->contentKey($title));
        $profile = $this->emptyProfile();
        $now = CarbonImmutable::now();

        foreach ($history as $position => $entry) {
            $type = $entry->media_type === 'TV_SHOW' ? 'tv_show' : 'movie';
            $key = $type.':'.$entry->media_id;
            $title = $titles->get($key);
            if (! $title instanceof Model) {
                continue;
            }

            $progress = (int) $entry->progress_seconds;
            $total = (int) ($entry->total_seconds ?? 0);
            // Ignore accidental starts when learning tastes. The history table
            // identifies the title, but does not record a selected translation.
            if ($progress < 120 && ! ($total > 0 && $progress >= 30 && $progress / $total >= 0.5)) {
                continue;
            }
            $profile['has_history'] = true;
            $isComplete = $total > 0 && $progress / $total >= 0.95;
            if ($isComplete) {
                $profile['watched'][$key] = true;
            }

            $daysAgo = $entry->last_watched_at
                ? max(0, $entry->last_watched_at->diffInDays($now))
                : 90;
            $recency = max(0.35, 3.5 - ($daysAgo / 30));
            $positionWeight = max(0.5, 1.5 - ($position / 80));
            $weight = $recency * $positionWeight;

            foreach ($title->genres as $genre) {
                $this->increment($profile['genres'], (int) $genre->id, $weight);
            }
            // Only the VJ attached to the watched title is available here;
            // do not infer a selected translation from another version.
            if ($title->vj_id) {
                $this->increment($profile['vjs'], (int) $title->vj_id, $weight);
                $profile['vj_titles'][(int) $title->vj_id][$key] = true;
            }
            if ($title->category_id) {
                $this->increment($profile['categories'], (int) $title->category_id, $weight);
            }
            $language = $this->language($title);
            if ($language !== null) {
                $this->increment($profile['languages'], $language, $weight);
            }
        }

        return $profile;
    }

    /**
     * @return array{has_history: bool, watched: array<string, bool>, genres: array<int, float>, vjs: array<int, float>, languages: array<string, float>, categories: array<int, float>}
     */
    private function emptyProfile(): array
    {
        return [
            'has_history' => false,
            'watched' => [],
            'genres' => [],
            'vjs' => [],
            'vj_titles' => [],
            'languages' => [],
            'categories' => [],
        ];
    }

    /**
     * The viewer's strongest genres, most weighted first (empty for guests or
     * viewers without meaningful history). Used for genre spotlight rails.
     *
     * @return array<int, int>
     */
    public function favoriteGenreIds(?User $user, int $count = 4): array
    {
        if (! $user) {
            return [];
        }

        return $this->topKeys($this->preferenceProfile($user)['genres'], $count);
    }

    /**
     * How much this viewer leans towards each genre and VJ, from 0 to 1. Used
     * to order search results that match equally well; empty for guests.
     *
     * @return array{genres: array<int, float>, vjs: array<int, float>}
     */
    public function tasteWeights(?User $user): array
    {
        if (! $user) {
            return ['genres' => [], 'vjs' => []];
        }

        return Cache::remember(
            'recommendations:taste:v1:'.$user->id.':'.$this->historyVersion($user),
            self::CACHE_TTL_SECONDS,
            function () use ($user): array {
                $profile = $this->preferenceProfile($user);
                $scale = static function (array $weights): array {
                    $top = $weights === [] ? 0.0 : max($weights);

                    return $top > 0 ? array_map(static fn (float $weight): float => round($weight / $top, 3), $weights) : [];
                };

                return ['genres' => $scale($profile['genres']), 'vjs' => $scale($profile['vjs'])];
            },
        );
    }

    /** Evidence comes from distinct qualified titles, not catalogue size. */
    public function discoverySignals(?User $user): array
    {
        if (! $user) return ['personalized' => false, 'favorite_vjs' => []];
        $profile = $this->preferenceProfile($user);
        $eligible = array_filter($profile['vj_titles'], fn (array $titles): bool => count($titles) >= 2);
        $ids = array_keys($eligible);
        usort($ids, fn ($a, $b): int => ($profile['vjs'][$b] ?? 0) <=> ($profile['vjs'][$a] ?? 0));
        $ids = array_slice($ids, 0, 3);
        $names = VJ::query()->where('is_active', true)->whereIn('id', $ids)->pluck('name', 'id');
        $vjs = [];
        foreach ($ids as $id) {
            if ($names->has($id)) $vjs[] = ['id' => (int) $id, 'name' => $names[$id]];
        }
        return ['personalized' => $profile['has_history'], 'favorite_vjs' => $vjs];
    }

    /**
     * @return Collection<int, Movie|TVShow>
     */
    /**
     * @param array{genres: array<int, float>, vjs: array<int, float>} $profile
     * @return Collection<int, Movie|TVShow>
     */
    private function candidatePool(string $type, array $profile = []): Collection
    {
        $sources = [];
        if ($type === 'movie' || $type === 'mixed') {
            $sources[] = fn (): Builder => Movie::query()->where('media_type', 'MOVIE');
        }
        if ($type === 'tv_show' || $type === 'mixed') {
            $sources[] = fn (): Builder => TVShow::query();
        }

        $topGenres = $this->topKeys($profile['genres'] ?? [], 4);
        $topVjs = $this->topKeys($profile['vjs'] ?? [], 3);
        $seed = (int) CarbonImmutable::now()->format('Ymd');

        $models = collect();
        foreach ($sources as $source) {
            // Popular titles.
            $models = $models->concat($this->baseCandidates($source())->limit(self::POPULAR_POOL)->get());
            // Newest titles, regardless of views.
            $models = $models->concat($this->visibleCandidates($source())
                ->orderByRaw('COALESCE('.$source()->getModel()->getTable().'.published_at, '.$source()->getModel()->getTable().'.created_at) DESC')
                ->limit(self::FRESH_POOL)
                ->get());
            // The viewer's genres and VJs across the whole catalogue.
            if ($topGenres !== [] || $topVjs !== []) {
                $table = $source()->getModel()->getTable();
                $models = $models->concat($this->visibleCandidates($source())
                    ->where(function (Builder $query) use ($topGenres, $topVjs, $table): void {
                        if ($topGenres !== []) {
                            $query->whereHas('genres', fn (Builder $genres) => $genres->whereIn('genres.id', $topGenres));
                        }
                        if ($topVjs !== []) {
                            $query->orWhereIn("{$table}.vj_id", $topVjs);
                        }
                    })
                    ->orderByRaw('RAND(?)', [$seed])
                    ->limit(self::PERSONAL_POOL)
                    ->get());
            }
            // Older titles that would otherwise never resurface, rotated daily.
            $table = $source()->getModel()->getTable();
            $models = $models->concat($this->visibleCandidates($source())
                ->whereRaw("COALESCE({$table}.published_at, {$table}.created_at) < ?", [CarbonImmutable::now()->subDays(self::LONG_TAIL_AFTER_DAYS)])
                ->orderByRaw('RAND(?)', [$seed + 7])
                ->limit(self::LONG_TAIL_POOL)
                ->get());
        }

        return $models->unique(fn (Model $model): string => $this->contentKey($model))->values();
    }

    private function visibleCandidates(Builder $query): Builder
    {
        $table = $query->getModel()->getTable();

        return $query
            ->where("{$table}.is_active", true)
            ->where("{$table}.content_status", 'published')
            ->publiclyVisible()
            ->visibleOnCurrentPlatform()
            ->with(['genres:id,name', 'vj:id,name', 'category:id']);
    }

    private function baseCandidates(Builder $query): Builder
    {
        $table = $query->getModel()->getTable();

        return $this->visibleCandidates($query)
            ->orderByRaw("({$table}.views_count + {$table}.manual_views) DESC")
            ->orderByRaw("COALESCE({$table}.published_at, {$table}.created_at) DESC")
            ->orderBy("{$table}.id")
            ->limit(self::CANDIDATE_LIMIT);
    }

    /**
     * @param array<int|string, float> $weights
     * @return array<int, int>
     */
    private function topKeys(array $weights, int $count): array
    {
        arsort($weights);

        return array_map('intval', array_slice(array_keys($weights), 0, $count));
    }

    /**
     * @param array{genres: array<int, float>, vjs: array<int, float>, languages: array<string, float>, categories: array<int, float>} $profile
     */
    private function score(Movie|TVShow $candidate, array $profile, bool $personalized): float
    {
        $views = (int) $candidate->views_count + (int) $candidate->manual_views;
        $popularity = log($views + 1) * 0.35;
        $publishedAt = $candidate->published_at ?? $candidate->created_at;
        // Full boost for two weeks, fading to nothing at 90 days (was a 60-day cliff).
        $ageDays = $publishedAt ? max(0, $publishedAt->diffInDays(CarbonImmutable::now())) : 365;
        $freshness = $ageDays <= 14 ? 2.0 : max(0.0, 2.0 * (1 - (($ageDays - 14) / 76)));
        $rating = (float) ($candidate->rating ?? 0);
        $quality = $rating > 0 ? min(10.0, $rating) / 10 * 0.8 : 0.0;

        if (! $personalized) {
            return $popularity + $freshness;
        }

        $score = $popularity + $freshness + $quality;
        foreach ($candidate->genres as $genre) {
            $score += ($profile['genres'][(int) $genre->id] ?? 0.0) * 2.5;
        }
        if ($candidate->vj_id) {
            $score += ($profile['vjs'][(int) $candidate->vj_id] ?? 0.0) * 1.25;
        }
        if ($candidate->category_id) {
            $score += ($profile['categories'][(int) $candidate->category_id] ?? 0.0) * 0.7;
        }
        $language = $this->language($candidate);
        if ($language !== null) {
            $score += ($profile['languages'][$language] ?? 0.0) * 1.0;
        }

        return $score;
    }

    /**
     * @param array{genres: array<int, float>, vjs: array<int, float>, languages: array<string, float>, categories: array<int, float>} $profile
     */
    private function reason(Movie|TVShow $candidate, array $profile, bool $personalized): string
    {
        if ($personalized) {
            $matchedGenre = $candidate->genres
                ->first(fn ($genre): bool => isset($profile['genres'][(int) $genre->id]));
            $genreName = trim((string) ($matchedGenre?->name ?? ''));
            if ($genreName !== '') {
                return 'Because you enjoy '.$genreName;
            }
            if ($candidate->vj_id && isset($profile['vjs'][(int) $candidate->vj_id])) {
                return 'More from '.($candidate->vj?->name ?? 'a VJ you follow');
            }
        }

        $publishedAt = $candidate->published_at ?? $candidate->created_at;
        if ($publishedAt && $publishedAt->greaterThan(CarbonImmutable::now()->subDays(30))) {
            return 'New on NaraBox TV';
        }

        return 'Popular on NaraBox TV';
    }

    /**
     * @param Collection<int, Movie|TVShow> $ranked
     * @return Collection<int, Movie|TVShow>
     */
    private function diversify(Collection $ranked, int $limit): Collection
    {
        $selected = collect();
        $vjCounts = [];
        $genreCounts = [];
        $films = [];

        // One translation per film: several VJ versions of the same title
        // would otherwise crowd a short rail.
        $ranked = $ranked->filter(function (Model $candidate) use (&$films): bool {
            $key = CatalogTitleKey::base($candidate->title);
            if ($key === '') {
                return true;
            }
            if (isset($films[$key])) {
                return false;
            }
            $films[$key] = true;

            return true;
        })->values();

        foreach ($ranked as $candidate) {
            if ($selected->count() >= $limit) {
                break;
            }

            $vjId = $candidate->vj_id ? (int) $candidate->vj_id : null;
            $genreId = $candidate->genres->first()?->id;
            if (($vjId !== null && ($vjCounts[$vjId] ?? 0) >= self::MAX_PER_VJ)
                || ($genreId !== null && ($genreCounts[$genreId] ?? 0) >= self::MAX_PER_PRIMARY_GENRE)) {
                continue;
            }

            $selected->push($candidate);
            if ($vjId !== null) {
                $vjCounts[$vjId] = ($vjCounts[$vjId] ?? 0) + 1;
            }
            if ($genreId !== null) {
                $genreCounts[$genreId] = ($genreCounts[$genreId] ?? 0) + 1;
            }
        }

        // Small catalogues should not lose results just because every remaining
        // title shares a genre or VJ. Fill the final slots deterministically.
        return $selected
            ->concat($ranked->reject(fn (Model $candidate): bool => $selected->contains($candidate)))
            ->take($limit)
            ->values();
    }

    private function compare(Model $left, Model $right): int
    {
        $score = (float) ($right->recommendation_score ?? 0) <=> (float) ($left->recommendation_score ?? 0);
        if ($score !== 0) {
            return $score;
        }

        $leftDate = $left->published_at ?? $left->created_at;
        $rightDate = $right->published_at ?? $right->created_at;
        $date = ($rightDate?->getTimestamp() ?? 0) <=> ($leftDate?->getTimestamp() ?? 0);
        if ($date !== 0) {
            return $date;
        }

        return (int) $left->id <=> (int) $right->id;
    }

    private function contentKey(Model $model): string
    {
        return ($model instanceof TVShow ? 'tv_show' : 'movie').':'.$model->getKey();
    }

    private function language(Model $model): ?string
    {
        $value = strtolower(trim((string) ($model->translation_language ?: $model->language ?: $model->original_language ?: '')));

        return $value !== '' ? $value : null;
    }

    /** @param array<int|string, float> $weights */
    private function increment(array &$weights, int|string $key, float $amount): void
    {
        $weights[$key] = ($weights[$key] ?? 0.0) + $amount;
    }

    private function historyVersion(User $user): string
    {
        $latest = WatchHistory::query()->where('user_id', $user->id)->max('updated_at');

        return $latest ? (string) strtotime((string) $latest) : 'none';
    }
}
