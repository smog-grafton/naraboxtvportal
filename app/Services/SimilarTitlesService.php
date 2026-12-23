<?php

namespace App\Services;

use App\Models\Movie;
use App\Models\TVShow;
use App\Support\CatalogTitleKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Scores a bounded candidate pool in-memory (no per-row queries) using a fixed
 * signal priority: shared genres/tags >> language/category/country >> shared
 * cast >> VJ affinity >> a tiny popularity tie-break. Movies/TV shows recommending
 * "the wrong content type" is prevented structurally by which pools are
 * queried (see forMovie/forTvShow), not by a scoring bonus.
 *
 * Legacy quirk: a `movies` row can have media_type=SERIES (content authored
 * before the dedicated tv_shows table existed). Its true peer group is the
 * whole "show" universe, so both directions union that legacy pool with the
 * dedicated TVShow table.
 */
class SimilarTitlesService
{
    private const CANDIDATE_POOL_LIMIT = 200;

    /** Other titles by the same VJ join the pool so a familiar voice can fill the gaps. */
    private const SAME_VJ_POOL_LIMIT = 24;

    // Small, bounded tie-breakers: together they stay below one shared tag (3.0),
    // so they only reorder titles that are equally similar.
    private const WEIGHT_QUALITY = 1.0;

    private const WEIGHT_FRESH = 0.5;

    private const FRESH_DAYS = 120;

    private const DAILY_ROTATION = 0.35;

    private const MIN_LIMIT = 1;

    private const MAX_LIMIT = 20;

    private const DEFAULT_LIMIT = 10;

    private const WEIGHT_PER_GENRE = 10.0;

    // VJ affinity helps a viewer discover a familiar voice, but cannot make
    // otherwise unrelated titles look highly similar.
    private const WEIGHT_VJ = 3.0;

    private const WEIGHT_PER_TAG = 3.0;

    private const WEIGHT_RELEASE_PERIOD = 0.75;

    private const WEIGHT_LANGUAGE = 1.5;

    private const WEIGHT_CATEGORY = 1.5;

    private const WEIGHT_COUNTRY = 1.0;

    private const WEIGHT_PER_CAST = 0.6;

    private const MAX_CAST_SCORED = 3;

    private const POPULARITY_TIEBREAK_FACTOR = 0.01;

    public function forMovie(Movie $movie, int $limit = self::DEFAULT_LIMIT): Collection
    {
        $isLegacySeries = $movie->media_type === 'SERIES';

        $poolBuilders = $isLegacySeries
            ? [
                fn (array $genreIds, bool $requireGenre): Builder => $this->baseQuery(
                    Movie::query()->where('media_type', 'SERIES')->where('id', '!=', $movie->id),
                    $genreIds,
                    $requireGenre
                ),
                fn (array $genreIds, bool $requireGenre): Builder => $this->baseQuery(
                    TVShow::query(),
                    $genreIds,
                    $requireGenre
                ),
            ]
            : [
                fn (array $genreIds, bool $requireGenre): Builder => $this->baseQuery(
                    Movie::query()->where('media_type', 'MOVIE')->where('id', '!=', $movie->id),
                    $genreIds,
                    $requireGenre
                ),
            ];

        return $this->cached($movie, $limit, fn (): Collection => $this->rank($movie, $poolBuilders, $limit));
    }

    public function forTvShow(TVShow $show, int $limit = self::DEFAULT_LIMIT): Collection
    {
        $poolBuilders = [
            fn (array $genreIds, bool $requireGenre): Builder => $this->baseQuery(
                TVShow::query()->where('id', '!=', $show->id),
                $genreIds,
                $requireGenre
            ),
            fn (array $genreIds, bool $requireGenre): Builder => $this->baseQuery(
                Movie::query()->where('media_type', 'SERIES'),
                $genreIds,
                $requireGenre
            ),
        ];

        return $this->cached($show, $limit, fn (): Collection => $this->rank($show, $poolBuilders, $limit));
    }

    /**
     * @param  array<int, callable(array<int,int>, bool): Builder>  $poolBuilders
     */
    private function rank(Model $source, array $poolBuilders, int $limit): Collection
    {
        $limit = max(self::MIN_LIMIT, min(self::MAX_LIMIT, $limit));

        $source->loadMissing(['genres', 'actors', 'vj']);
        $genreIds = $source->genres->pluck('id')->all();
        $actorIds = $source->actors->pluck('id')->all();

        $primary = $this->fetchAndScore($poolBuilders, $genreIds, $actorIds, $source, requireGenre: ! empty($genreIds));
        if ($source->vj_id) {
            $primary = $primary->concat($this->fetchAndScore(
                $poolBuilders,
                $genreIds,
                $actorIds,
                $source,
                requireGenre: false,
                vjId: (int) $source->vj_id,
            ));
        }

        $selected = $this->distinctFilms($source, $primary->sortByDesc('similarity_score'))->take($limit)->values();

        // Fallback: only top up missing slots with trending titles, never blended into the ranked list.
        if ($selected->count() < $limit) {
            $seen = $selected->map(fn (Model $m): string => get_class($m).':'.$m->getKey())->all();
            $need = $limit - $selected->count();

            $seenFilms = $selected->map(fn (Model $m): string => CatalogTitleKey::base($m->title))->all();
            $fallback = $this->distinctFilms($source, $this->fetchAndScore($poolBuilders, [], $actorIds, $source, requireGenre: false)
                ->reject(fn (Model $m): bool => in_array(get_class($m).':'.$m->getKey(), $seen, true)
                    || in_array(CatalogTitleKey::base($m->title), $seenFilms, true))
                ->sortByDesc(fn (Model $m): int => (int) ($m->views_count ?? 0) + (int) ($m->manual_views ?? 0)))
                ->take($need)
                ->values();

            $selected = $selected->concat($fallback)->values();
        }

        return $selected->map(function (Model $candidate) use ($source, $genreIds): Model {
            $sameVj = $source->vj_id && $candidate->vj_id === $source->vj_id;
            $sharedGenres = $candidate->genres->pluck('id')->intersect($genreIds)->count();
            $kind = $source instanceof TVShow || ($source instanceof Movie && $source->media_type === 'SERIES')
                ? 'shows'
                : 'movies';

            $sourceTitle = CatalogTitleKey::display($source->title);
            $vjName = trim((string) ($source->vj?->name ?? ''));
            $candidate->recommendation_reason = match (true) {
                $sameVj && $vjName !== '' => 'More from '.$vjName,
                $sharedGenres > 0 && $sourceTitle !== '' => 'Because you watched '.$sourceTitle,
                $sharedGenres > 0 => 'Similar '.$kind,
                $sameVj => 'From a related VJ',
                default => 'Popular on NaraBox TV',
            };

            return $candidate;
        });
    }

    private function baseQuery(Builder $query, array $genreIds, bool $requireGenre): Builder
    {
        $query->where('is_active', true)
            ->publiclyVisible()
            ->visibleOnCurrentPlatform()
            ->with(['genres', 'actors', 'originCountry', 'productionCompanies', 'catalogCollections']);

        if ($requireGenre && ! empty($genreIds)) {
            // Best genre overlap first, then a daily rotation among equals. Ordering
            // this pool by views alone meant older or less-watched matches could never
            // be suggested once a catalogue grew past the pool size.
            return $query
                ->whereHas('genres', fn (Builder $q) => $q->whereIn('genres.id', $genreIds))
                ->withCount(['genres as shared_genre_count' => fn (Builder $q) => $q->whereIn('genres.id', $genreIds)])
                ->orderByDesc('shared_genre_count')
                ->orderByRaw('RAND(?)', [$this->dailySeed()])
                ->limit(self::CANDIDATE_POOL_LIMIT);
        }

        return $query->orderByRaw('(views_count + manual_views) DESC')->limit(self::CANDIDATE_POOL_LIMIT);
    }

    /**
     * Keep one translation per film and never suggest another translation of
     * the title being watched.
     *
     * @param  Collection<int, Model>  $ranked
     * @return Collection<int, Model>
     */
    private function distinctFilms(Model $source, Collection $ranked): Collection
    {
        $sourceKey = CatalogTitleKey::base($source->title);
        $seen = [];

        return $ranked->filter(function (Model $candidate) use ($sourceKey, &$seen): bool {
            $key = CatalogTitleKey::base($candidate->title);
            if ($key === '') {
                return true;
            }
            if ($key === $sourceKey || isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;

            return true;
        })->values();
    }

    private function dailySeed(): int
    {
        return (int) CarbonImmutable::now()->format('Ymd');
    }

    /**
     * @param  array<int, callable(array<int,int>, bool): Builder>  $poolBuilders
     * @param  array<int,int>  $genreIds
     * @param  array<int,int>  $actorIds
     */
    private function fetchAndScore(array $poolBuilders, array $genreIds, array $actorIds, Model $source, bool $requireGenre, ?int $vjId = null): Collection
    {
        $pool = collect();
        foreach ($poolBuilders as $build) {
            $query = $build($genreIds, $requireGenre);
            if ($vjId !== null) {
                $query->where('vj_id', $vjId)->limit(self::SAME_VJ_POOL_LIMIT);
            }
            $pool = $pool->concat($query->get());
        }

        return $pool->unique(fn (Model $m): string => get_class($m).':'.$m->getKey())->values()->map(function (Model $candidate) use ($source, $genreIds, $actorIds) {
            $candidate->similarity_score = $this->score($candidate, $source, $genreIds, $actorIds);

            return $candidate;
        });
    }

    /**
     * @param  array<int,int>  $genreIds
     * @param  array<int,int>  $actorIds
     */
    private function score(Model $candidate, Model $source, array $genreIds, array $actorIds): float
    {
        $score = 0.0;

        $sharedGenres = $candidate->genres->pluck('id')->intersect($genreIds)->count();
        $score += $sharedGenres * self::WEIGHT_PER_GENRE;

        $sourceTags = $this->normalisedTags($source);
        $candidateTags = $this->normalisedTags($candidate);
        $score += count(array_intersect($sourceTags, $candidateTags)) * self::WEIGHT_PER_TAG;

        if ($source->vj_id && $candidate->vj_id === $source->vj_id) {
            $score += self::WEIGHT_VJ;
        }

        if ($source->language && $candidate->language === $source->language) {
            $score += self::WEIGHT_LANGUAGE;
        }

        if ($source->category_id && $candidate->category_id === $source->category_id) {
            $score += self::WEIGHT_CATEGORY;
        }

        if ($source->country && $candidate->country === $source->country) {
            $score += self::WEIGHT_COUNTRY;
        }

        $sharedCast = $candidate->actors->pluck('id')->intersect($actorIds)->take(self::MAX_CAST_SCORED)->count();
        $score += $sharedCast * self::WEIGHT_PER_CAST;

        if ($source->release_date && $candidate->release_date) {
            $yearGap = abs((int) $source->release_date->format('Y') - (int) $candidate->release_date->format('Y'));
            if ($yearGap <= 5) {
                $score += self::WEIGHT_RELEASE_PERIOD;
            }
        }

        $views = (int) ($candidate->views_count ?? 0) + (int) ($candidate->manual_views ?? 0);
        $score += log($views + 1) * self::POPULARITY_TIEBREAK_FACTOR;

        $rating = (float) ($candidate->rating ?? 0);
        if ($rating > 0) {
            $score += min(10.0, $rating) / 10 * self::WEIGHT_QUALITY;
        }

        $publishedAt = $candidate->published_at ?? $candidate->created_at;
        if ($publishedAt && $publishedAt->greaterThan(CarbonImmutable::now()->subDays(self::FRESH_DAYS))) {
            $score += self::WEIGHT_FRESH;
        }

        // Stable for a day per source/candidate pair, so lists rotate between days.
        $rotationSeed = $this->dailySeed().':'.get_class($source).':'.$source->getKey().':'.get_class($candidate).':'.$candidate->getKey();
        $score += (hexdec(substr(hash('sha256', $rotationSeed), 0, 6)) / 0xffffff) * self::DAILY_ROTATION;

        return $score;
    }

    /** @return array<int, string> */
    private function normalisedTags(Model $model): array
    {
        $tags = $model->tags;
        if (! is_array($tags)) {
            return [];
        }

        return collect($tags)
            ->filter(fn ($tag): bool => is_string($tag) && trim($tag) !== '')
            ->map(fn (string $tag): string => mb_strtolower(trim($tag)))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param callable(): Collection<int, Model> $resolve
     * @return Collection<int, Model>
     */
    private function cached(Model $source, int $limit, callable $resolve): Collection
    {
        if (app()->environment('testing')) {
            return $resolve();
        }

        $dimension = app(CatalogVisibilityService::class)->cacheDimension();
        $version = $source->updated_at?->getTimestamp() ?? 0;
        $key = implode(':', [
            'discovery',
            'similar',
            'v3',
            str_replace('\\', '_', $source::class),
            $source->getKey(),
            $version,
            max(self::MIN_LIMIT, min(self::MAX_LIMIT, $limit)),
            $dimension,
        ]);

        /** @var Collection<int, Model> $items */
        $items = Cache::remember($key, now()->addMinutes(15), $resolve);

        return $items;
    }
}
