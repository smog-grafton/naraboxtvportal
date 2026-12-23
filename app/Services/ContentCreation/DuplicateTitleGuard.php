<?php

namespace App\Services\ContentCreation;

use App\Models\Movie;
use App\Models\TVShow;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;

/**
 * Duplicate detection for translations: media kind + TMDB ID + VJ identity.
 *
 * The same TMDB title under another VJ is a different translation and is
 * allowed. Titles are never merged by title alone; a title/year match is
 * only a warning for review. Manual titles without a TMDB ID are untouched.
 */
class DuplicateTitleGuard
{
    public function find(string $kind, mixed $tmdbId, mixed $vjId, ?int $ignoreId = null): ?Model
    {
        $tmdbId = filter_var($tmdbId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($tmdbId === false) {
            return null;
        }
        $vjId = filled($vjId) ? (int) $vjId : null;

        return $this->query($kind)
            ->where('tmdb_id', $tmdbId)
            ->when($vjId === null, fn ($query) => $query->whereNull('vj_id'), fn ($query) => $query->where('vj_id', $vjId))
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->orderBy('id')
            ->first();
    }

    /**
     * Same VJ, same normalised title and release year, but a different or
     * missing TMDB ID: possibly the same translation entered manually.
     *
     * @return Collection<int, Model>
     */
    public function uncertainMatches(string $kind, ?string $title, ?string $date, mixed $vjId, mixed $tmdbId = null, ?int $ignoreId = null): Collection
    {
        $title = trim((string) $title);
        $year = TmdbTitleLookup::year($date);
        if ($title === '' || $year === null) {
            return new Collection;
        }
        $vjId = filled($vjId) ? (int) $vjId : null;
        $tmdbId = filled($tmdbId) ? (int) $tmdbId : null;

        return $this->query($kind)
            ->whereRaw('LOWER(title) = ?', [mb_strtolower($title)])
            ->whereYear('release_date', (int) $year)
            ->when($vjId === null, fn ($query) => $query->whereNull('vj_id'), fn ($query) => $query->where('vj_id', $vjId))
            ->when($tmdbId, fn ($query) => $query->where(fn ($q) => $q->whereNull('tmdb_id')->orWhere('tmdb_id', '!=', $tmdbId)))
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->limit(5)
            ->get();
    }

    /**
     * Serialise creation of one TMDB+VJ identity. The (tmdb_id, vj_id) unique
     * index already blocks races for translated titles; the lock also covers
     * untranslated titles, where NULL vj_id is not constrained by MySQL.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withCreationLock(string $kind, mixed $tmdbId, mixed $vjId, callable $callback): mixed
    {
        if (! filled($tmdbId)) {
            return $callback();
        }

        return Cache::lock('title-create:'.$kind.':'.(int) $tmdbId.':'.(filled($vjId) ? (int) $vjId : 'none'), 30)
            ->block(10, $callback);
    }

    public function isDuplicateViolation(\Throwable $exception): bool
    {
        return $exception instanceof UniqueConstraintViolationException
            && str_contains($exception->getMessage(), 'tmdb_id');
    }

    private function query(string $kind)
    {
        return $kind === 'tv'
            ? TVShow::query()
            : Movie::query()->where(fn ($query) => $query->whereNull('media_type')->orWhere('media_type', '!=', 'SERIES'));
    }
}
