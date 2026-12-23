<?php

namespace App\Services\Search;

use App\Models\Movie;
use App\Models\TVShow;
use App\Models\VJ;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Every published title in a compact, normalized list that the matcher can hold
 * in memory. It is only used to find candidates: the caller loads them again
 * through the normal visibility rules, so a stale entry can never leak a title.
 */
class TitleDictionary
{
    private const KEY = 'search:title_dictionary:v1';

    private const TTL_SECONDS = 600;

    private const WATCHED_COLUMNS = ['title', 'original_title', 'vj_id', 'is_active', 'content_status'];

    private ?TitleMatcher $matcher = null;

    private ?TitleMatcher $vjMatcher = null;

    /** Titles that look like what was typed, best first. */
    public function match(string $query, int $limit = 60): array
    {
        return $this->matcher()->match($query, $limit);
    }

    /** VJs whose name looks like what was typed ("vj juniour"), best first. */
    public function matchVjs(string $query, int $limit = 6): array
    {
        $this->vjMatcher ??= new TitleMatcher(VJ::query()
            ->toBase()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(static fn (object $vj): array => ['vj', (int) $vj->id, TitleText::vj($vj->name), '', '', 0.0])
            ->filter(static fn (array $row): bool => $row[2] !== '')
            ->values()
            ->all());

        return $this->vjMatcher->match($query, $limit);
    }

    /** Keep the list fresh when an editor adds, renames, hides or removes a title. */
    public static function watch(): void
    {
        $forget = static function (Model $model): void {
            if (! $model->exists || $model->wasRecentlyCreated || $model->wasChanged(self::WATCHED_COLUMNS)) {
                app(self::class)->forget();
            }
        };
        foreach ([Movie::class, TVShow::class] as $class) {
            $class::saved($forget);
            $class::deleted($forget);
        }
        VJ::saved(static fn () => app(self::class)->forget());
        VJ::deleted(static fn () => app(self::class)->forget());
    }

    public function forget(): void
    {
        $this->matcher = null;
        $this->vjMatcher = null;
        Cache::forget(self::KEY);
    }

    private function matcher(): TitleMatcher
    {
        if ($this->matcher !== null) {
            return $this->matcher;
        }

        // Compressed so that thousands of titles stay small in a database cache.
        $packed = Cache::get(self::KEY);
        $rows = is_string($packed) ? json_decode((string) @gzuncompress((string) base64_decode($packed)), true) : null;
        if (! is_array($rows)) {
            $rows = $this->build();
            Cache::put(self::KEY, base64_encode((string) gzcompress((string) json_encode($rows), 6)), self::TTL_SECONDS);
        }

        return $this->matcher = new TitleMatcher($rows);
    }

    /** @return list<array{0: string, 1: int, 2: string, 3: string, 4: string, 5: float}> */
    private function build(): array
    {
        $vjs = VJ::query()->pluck('name', 'id')->map(static fn (?string $name): string => TitleText::vj($name));
        $rows = [];
        foreach (['movie' => Movie::class, 'tv_show' => TVShow::class] as $type => $class) {
            $class::query()
                ->toBase()
                ->select(['id', 'title', 'original_title', 'vj_id', 'trending_score', 'views_count'])
                ->where('is_active', true)
                ->where('content_status', 'published')
                ->orderBy('id')
                ->get()
                ->each(static function (object $row) use (&$rows, $type, $vjs): void {
                    $title = TitleText::title($row->title);
                    if ($title === '') {
                        return;
                    }
                    $original = TitleText::title($row->original_title);
                    $rows[] = [
                        $type,
                        (int) $row->id,
                        $title,
                        $original === $title ? '' : $original,
                        (string) ($vjs[$row->vj_id] ?? ''),
                        round((float) $row->trending_score + log1p(max(0, (int) $row->views_count)), 2),
                    ];
                });
        }

        return $rows;
    }
}
