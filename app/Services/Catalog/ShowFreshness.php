<?php

namespace App\Services\Catalog;

use App\Models\Episode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What is new in a series: a whole new season, new episodes, or the series
 * itself. Every TV show card carries it, so viewers who already know a show
 * notice when it gains episodes instead of the update staying buried.
 *
 * An episode counts from the moment it became watchable: its publication time,
 * or the time its first video source arrived when that is later (seasons are
 * often imported as "coming soon" placeholders and filled in over weeks).
 * Placeholders without a source never count.
 *
 * Results are memoised for the request; prime() loads many shows in two queries.
 */
class ShowFreshness
{
    public const WINDOW_DAYS = 14;

    /** @var array<int, array<string, mixed>|null> */
    private array $memo = [];

    /**
     * @return array{
     *   kind: 'new_season'|'new_episodes'|'new_episode'|'new_series',
     *   label: string,
     *   detail: string,
     *   new_episode_count: int,
     *   season_number: int|null,
     *   latest_episode: array{season: int|null, episode: int|null, title: string|null},
     *   latest_episode_at: string,
     *   window_days: int
     * }|null
     */
    public function for(int $showId): ?array
    {
        if (! array_key_exists($showId, $this->memo)) {
            $this->prime([$showId]);
        }

        return $this->memo[$showId] ?? null;
    }

    /** @param iterable<int|string|null> $showIds */
    public function prime(iterable $showIds): void
    {
        $ids = collect($showIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0 && ! array_key_exists($id, $this->memo))
            ->unique()
            ->values();
        if ($ids->isEmpty()) {
            return;
        }
        foreach ($ids as $id) {
            $this->memo[$id] = null;
        }

        $now = CarbonImmutable::now();
        $since = $now->subDays(self::WINDOW_DAYS);
        $available = $this->availableAtSql();

        $recent = $this->playableEpisodes()
            ->whereIn('seasons.tv_show_id', $ids->all())
            ->select([
                'seasons.tv_show_id',
                'seasons.id as season_id',
                'seasons.number as season_number',
                'episodes.number as episode_number',
                'episodes.title as episode_title',
                DB::raw("{$available} as available_at"),
            ])
            ->havingRaw('available_at >= ? AND available_at <= ?', [$since->toDateTimeString(), $now->toDateTimeString()])
            ->get();
        if ($recent->isEmpty()) {
            return;
        }

        // When each touched season first became watchable, and whether the show
        // had anything watchable before the window (a new series has not).
        $seasonFirst = $this->playableEpisodes()
            ->whereIn('episodes.season_id', $recent->pluck('season_id')->unique()->all())
            ->select(['episodes.season_id', DB::raw("MIN({$available}) as first_at")])
            ->groupBy('episodes.season_id')
            ->pluck('first_at', 'season_id');
        $showsWithOlder = $this->playableEpisodes()
            ->whereIn('seasons.tv_show_id', $recent->pluck('tv_show_id')->unique()->all())
            ->whereRaw("{$available} < ?", [$since->toDateTimeString()])
            ->distinct()
            ->pluck('seasons.tv_show_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        foreach ($recent->groupBy('tv_show_id') as $showId => $episodes) {
            $this->memo[(int) $showId] = $this->describe(
                $episodes,
                $seasonFirst,
                $showsWithOlder->has((int) $showId),
                $since,
                $now,
            );
        }
    }

    /**
     * Shows that gained watchable episodes inside the window, most recent first.
     *
     * @param  array<int>|null  $within  restrict to these show ids
     * @return array<int, int>
     */
    public function recentlyUpdatedIds(int $limit = 40, ?array $within = null): array
    {
        if ($within !== null && $within === []) {
            return [];
        }
        $now = CarbonImmutable::now();
        $available = $this->availableAtSql();
        $query = $this->playableEpisodes()
            ->select(['seasons.tv_show_id', DB::raw("MAX({$available}) as latest_at")])
            ->groupBy('seasons.tv_show_id')
            ->havingRaw('latest_at >= ? AND latest_at <= ?', [
                $now->subDays(self::WINDOW_DAYS)->toDateTimeString(),
                $now->toDateTimeString(),
            ])
            ->orderByDesc('latest_at')
            ->limit($limit);
        if ($within !== null) {
            $query->whereIn('seasons.tv_show_id', $within);
        }

        return $query->pluck('seasons.tv_show_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Correlated "latest watchable episode" time for a tv_shows query (sorting by updates). */
    public function latestAvailableSubquery(): \Illuminate\Database\Query\Builder
    {
        return $this->playableEpisodes()
            ->whereColumn('seasons.tv_show_id', 'tv_shows.id')
            ->selectRaw('MAX('.$this->availableAtSql().')');
    }

    /** Forget memoised results (tests, long-running workers). */
    public function flush(): void
    {
        $this->memo = [];
    }

    /**
     * @param  Collection<int, object>  $episodes
     * @param  Collection<int|string, string>  $seasonFirst
     */
    private function describe(Collection $episodes, Collection $seasonFirst, bool $hasOlder, CarbonImmutable $since, CarbonImmutable $now): array
    {
        $latest = $episodes
            ->sortBy([['available_at', 'desc'], ['season_number', 'desc'], ['episode_number', 'desc']])
            ->first();
        $count = $episodes->count();
        $latestSeason = $latest->season_number !== null ? (int) $latest->season_number : null;
        $latestAt = CarbonImmutable::parse($latest->available_at);
        $thisWeek = $latestAt->greaterThanOrEqualTo($now->subDays(7));

        $seasonStartedInWindow = function (object $episode) use ($seasonFirst, $since): bool {
            $first = $seasonFirst->get($episode->season_id);

            return $first !== null && CarbonImmutable::parse($first)->greaterThanOrEqualTo($since);
        };

        if (! $hasOlder) {
            $kind = 'new_series';
            $label = 'New Series';
            $detail = $count === 1 ? 'Episode 1 now streaming' : "{$count} episodes now streaming";
        } elseif ($latestSeason !== null && $latestSeason > 1 && $seasonStartedInWindow($latest)) {
            $kind = 'new_season';
            $label = "New Season {$latestSeason}";
            $inSeason = $episodes->where('season_id', $latest->season_id)->count();
            $detail = $inSeason === 1
                ? "Season {$latestSeason} premiere now streaming"
                : "Season {$latestSeason} · {$inSeason} episodes now streaming";
        } elseif ($count > 1) {
            $kind = 'new_episodes';
            $label = "{$count} New Episodes";
            $detail = ($thisWeek ? 'Added this week' : 'Added recently').$this->episodeSuffix($latest);
        } else {
            $kind = 'new_episode';
            $label = 'New Episode';
            $detail = ($thisWeek ? 'Added this week' : 'Added recently').$this->episodeSuffix($latest);
        }

        return [
            'kind' => $kind,
            'label' => $label,
            'detail' => $detail,
            'new_episode_count' => $count,
            'season_number' => $latestSeason,
            'latest_episode' => [
                'season' => $latestSeason,
                'episode' => $latest->episode_number !== null ? (int) $latest->episode_number : null,
                'title' => $latest->episode_title ?: null,
            ],
            'latest_episode_at' => $latestAt->toIso8601String(),
            'window_days' => self::WINDOW_DAYS,
        ];
    }

    private function episodeSuffix(object $episode): string
    {
        if ($episode->season_number === null || $episode->episode_number === null) {
            return '';
        }

        return " · Latest S{$episode->season_number}:E{$episode->episode_number}";
    }

    /** Published, active episodes that have something to play. */
    private function playableEpisodes()
    {
        $morph = (new Episode)->getMorphClass();

        return DB::table('episodes')
            ->join('seasons', 'seasons.id', '=', 'episodes.season_id')
            ->where('episodes.is_active', true)
            ->where(fn ($q) => $q->whereNull('episodes.publication_status')->orWhere('episodes.publication_status', 'published'))
            ->where(function ($q) use ($morph) {
                $q->whereRaw("TRIM(COALESCE(episodes.video_url, '')) <> ''")
                    ->orWhereExists(fn ($sources) => $sources->select(DB::raw(1))
                        ->from('video_sources')
                        ->whereColumn('video_sources.sourceable_id', 'episodes.id')
                        ->where('video_sources.sourceable_type', $morph));
            });
    }

    /** The later of publication and the first video source arriving. */
    private function availableAtSql(): string
    {
        $morph = addslashes((new Episode)->getMorphClass());
        $released = 'COALESCE(episodes.published_at, episodes.created_at)';
        $firstSource = "(SELECT MIN(video_sources.created_at) FROM video_sources WHERE video_sources.sourceable_id = episodes.id AND video_sources.sourceable_type = '{$morph}')";

        return "GREATEST({$released}, COALESCE({$firstSource}, {$released}))";
    }
}
