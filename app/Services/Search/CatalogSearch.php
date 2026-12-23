<?php

namespace App\Services\Search;

use App\Models\Movie;
use App\Models\TVShow;
use App\Models\User;
use App\Services\RecommendationService;
use App\Services\SearchRelevanceService;
use App\Services\SimilarTitlesService;
use App\Support\CatalogTitleKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Finds the movies and series a viewer meant.
 *
 * Titles come from two places: the typo-tolerant title dictionary, and a plain
 * database search over titles, descriptions, genres, VJs, studios, collections
 * and countries. How well the words match always decides the order; what the
 * viewer usually watches and what is popular only settle near-ties.
 */
class CatalogSearch
{
    private const POOL = 120;

    private const LIMIT = 40;

    private const RELATED = 12;

    /** From here up, the title itself matches; below, only its description, genre or VJ. */
    private const TITLE_MATCH = 30_000;

    /** The typed text appears in the title letter for letter. */
    private const AS_WRITTEN = 76_000;

    private const TASTE_POINTS = 2_000;

    private const POPULARITY_POINTS = 1_500;

    private const RELATIONS = ['genres', 'vj', 'category', 'originCountry', 'productionCompanies', 'catalogCollections'];

    public function __construct(
        private readonly TitleDictionary $dictionary,
        private readonly SearchRelevanceService $relevance,
        private readonly RecommendationService $recommendations,
        private readonly SimilarTitlesService $similar,
    ) {}

    /**
     * @return array{titles: Collection<int, Movie|TVShow>, match: 'exact'|'close'|'none', did_you_mean: ?string}
     */
    public function search(string $query, ?User $user = null): array
    {
        $hits = [];
        foreach ($this->dictionary->match($query) as $hit) {
            $hits[$hit['type'].':'.$hit['id']] = $hit;
        }
        $taste = $this->recommendations->tasteWeights($user);

        $ranked = collect([Movie::class, TVShow::class])
            ->flatMap(fn (string $class): Collection => $this->candidates($class, $query, $hits))
            ->map(function (Model $title) use ($query, $hits, $taste): array {
                $hit = $hits[self::key($title)] ?? null;
                $words = $this->wordPoints($query, $title);
                $guess = $hit !== null ? $this->relevance->matchPoints($hit) : 0;

                return [
                    'title' => $title,
                    'match' => max($words, $guess),
                    // Only guessed at: the typed words are not in the title as written.
                    'close' => $words < self::AS_WRITTEN && $hit !== null && $hit['kind'] === TitleMatcher::CLOSE,
                    'total' => max($words, $guess) + $this->tastePoints($title, $taste) + $this->popularityPoints($title),
                ];
            })
            ->sort(static fn (array $a, array $b): int => ($b['total'] <=> $a['total'])
                ?: ((float) $b['title']->rating <=> (float) $a['title']->rating)
                ?: strcmp((string) $a['title']->title, (string) $b['title']->title)
                ?: ($a['title']->id <=> $b['title']->id))
            ->values();

        $best = $ranked->first();
        if ($best !== null && $best['match'] >= self::TITLE_MATCH) {
            // The title was found: leave out films that only mention those words in passing.
            $ranked = $ranked->filter(static fn (array $row): bool => $row['match'] >= 3_000)->values();
        }

        return [
            'titles' => $ranked->take(self::LIMIT)->pluck('title')->values(),
            'match' => $best === null ? 'none' : ($best['close'] ? 'close' : 'exact'),
            'did_you_mean' => $best !== null && $best['close'] ? CatalogTitleKey::display($best['title']->title) : null,
        ];
    }

    /**
     * Something good to watch next to the results, so a search never dead-ends.
     *
     * @param  Collection<int, Movie|TVShow>  $titles  the results already on screen
     * @return array{heading: string, titles: Collection<int, Movie|TVShow>}
     */
    public function related(Collection $titles, ?User $user = null): array
    {
        $shown = $titles->mapWithKeys(static fn (Model $title): array => [self::key($title) => true]);
        $films = $titles->mapWithKeys(static fn (Model $title): array => [CatalogTitleKey::base($title->title) => true]);
        $unseen = static fn (Collection $items): Collection => $items
            ->reject(static fn (Model $title): bool => $shown->has(self::key($title)) || $films->has(CatalogTitleKey::base($title->title)))
            // A film can be listed once per VJ; suggest it once.
            ->unique(static fn (Model $title): string => CatalogTitleKey::base($title->title))
            ->take(self::RELATED)
            ->values();

        $source = $titles->first();
        if ($source !== null) {
            $alike = $unseen($source instanceof TVShow ? $this->similar->forTvShow($source, 20) : $this->similar->forMovie($source, 20));
            if ($alike->count() >= 4) {
                return ['heading' => 'More like '.CatalogTitleKey::display($source->title), 'titles' => $this->loaded($alike)];
            }
        }

        $personal = $this->recommendations->tasteWeights($user)['genres'] !== [];

        return [
            'heading' => $personal ? 'Picked for you' : 'Popular on NaraBox',
            'titles' => $this->loaded($unseen($this->recommendations->forUser($user, 'mixed', 20))),
        ];
    }

    public static function key(Model $title): string
    {
        return ($title instanceof TVShow ? 'tv_show' : 'movie').':'.$title->getKey();
    }

    /**
     * @param  class-string<Movie|TVShow>  $class
     * @param  array<string, array{type: string, id: int}>  $hits
     * @return Collection<int, Movie|TVShow>
     */
    private function candidates(string $class, string $query, array $hits): Collection
    {
        $type = $class === TVShow::class ? 'tv_show' : 'movie';
        $ids = array_values(array_map(
            static fn (array $hit): int => $hit['id'],
            array_filter($hits, static fn (array $hit): bool => $hit['type'] === $type),
        ));
        $visible = static fn (): Builder => $class::query()
            ->where('is_active', true)
            ->publiclyVisible()
            ->visibleOnCurrentPlatform()
            ->with(self::RELATIONS);

        $found = $ids === [] ? collect() : $visible()->whereIn('id', $ids)->get();

        $title = $this->relevance->titleIntent($query);
        $phrase = '%'.self::escapeLike($title).'%';
        $name = '%'.self::escapeLike($query).'%';
        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}\']+/u', $title) ?: [], static fn (string $word): bool => mb_strlen($word) >= 3));

        $mentioned = $visible()
            ->whereNotIn('id', $ids)
            ->where(function (Builder $any) use ($phrase, $name, $words): void {
                $any->where('title', 'like', $phrase)
                    ->orWhere('original_title', 'like', $phrase)
                    ->orWhere('description', 'like', $phrase);
                foreach (['genres', 'vj', 'productionCompanies', 'catalogCollections', 'originCountry'] as $relation) {
                    $any->orWhereHas($relation, static fn (Builder $related): Builder => $related->where('name', 'like', $name));
                }
                if (count($words) >= 2) {
                    $any->orWhere(function (Builder $all) use ($words): void {
                        foreach (array_slice($words, 0, 6) as $word) {
                            $like = '%'.self::escapeLike($word).'%';
                            $all->where(static fn (Builder $one): Builder => $one->where('title', 'like', $like)->orWhere('description', 'like', $like));
                        }
                    });
                }
            })
            ->orderByRaw('CASE WHEN title LIKE ? THEN 0 WHEN title LIKE ? THEN 1 ELSE 2 END', [mb_substr($phrase, 1), $phrase])
            ->orderByDesc('trending_score')
            ->orderByDesc('views_count')
            ->orderBy('id')
            ->limit(self::POOL)
            ->get();

        return $found->concat($mentioned);
    }

    private function wordPoints(string $query, Model $title): int
    {
        $points = $this->relevance->score(
            $query,
            (string) $title->title,
            $title->description,
            $title->genres->pluck('name')->all(),
            $title->vj?->name,
            $title->original_title,
        );
        $needle = TitleText::normalize($query);
        if ($needle === '') {
            return $points;
        }

        // Asking for a VJ by name means their whole catalogue.
        if ($title->vj !== null && $needle === TitleText::normalize($title->vj->name) && $points < 60_000) {
            return 60_000;
        }
        $names = $title->productionCompanies->pluck('name')
            ->concat($title->catalogCollections->pluck('name'))
            ->push($title->originCountry?->name);
        foreach ($names as $name) {
            if (str_contains(TitleText::normalize($name), $needle)) {
                return $points + 4_000;
            }
        }

        return $points;
    }

    /** @param array{genres: array<int, float>, vjs: array<int, float>} $taste */
    private function tastePoints(Model $title, array $taste): int
    {
        if ($taste['genres'] === [] && $taste['vjs'] === []) {
            return 0;
        }
        $genre = $title->genres->max(static fn (Model $genre): float => $taste['genres'][$genre->id] ?? 0.0) ?? 0.0;
        $vj = $title->vj_id ? ($taste['vjs'][$title->vj_id] ?? 0.0) : 0.0;

        return (int) round(self::TASTE_POINTS * (0.5 * $genre + 0.5 * $vj));
    }

    private function popularityPoints(Model $title): int
    {
        $signal = max(0.0, (float) $title->trending_score) + max(0, (int) $title->views_count);

        return (int) min(self::POPULARITY_POINTS, round(110 * log1p($signal)));
    }

    /**
     * @param  Collection<int, Movie|TVShow>  $titles
     * @return Collection<int, Movie|TVShow>
     */
    private function loaded(Collection $titles): Collection
    {
        foreach ($titles->groupBy(static fn (Model $title): string => $title::class) as $group) {
            $group->first()->newCollection($group->all())->loadMissing(self::RELATIONS);
        }

        return $titles;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
