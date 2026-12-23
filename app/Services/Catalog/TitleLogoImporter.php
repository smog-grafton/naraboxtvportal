<?php

namespace App\Services\Catalog;

use App\Models\Movie;
use App\Models\TVShow;
use App\Services\TmdbService;

/**
 * Title logos (transparent wordmarks) for movies and TV shows, copied from
 * TMDB into the same public storage target as posters and backdrops.
 *
 * Fill-only by default: a logo staff uploaded is never replaced unless the
 * caller asks for it. A logo that still points at image.tmdb.org is copied to
 * storage (compare-and-set, so a concurrent staff upload wins).
 */
class TitleLogoImporter
{
    public const STORED = 'stored';

    public const KEPT = 'kept';

    public const NOT_FOUND = 'not_found';

    public const NO_TMDB_ID = 'no_tmdb_id';

    public const FAILED = 'failed';

    public const CHANGED_BY_STAFF = 'changed_by_staff';

    public function __construct(private readonly TmdbService $tmdb) {}

    /** @return array{status: string, logo: ?string} */
    public function import(Movie|TVShow $title, bool $replace = false): array
    {
        $current = trim((string) $title->logo);

        if ($current !== '' && ! $replace) {
            if (! str_contains($current, 'image.tmdb.org/')) {
                return ['status' => self::KEPT, 'logo' => $current];
            }

            return $this->save($title, $current, $this->tmdb->downloadImage($current, 'w500', 'logo'));
        }

        if (! $title->tmdb_id) {
            return ['status' => self::NO_TMDB_ID, 'logo' => $current ?: null];
        }

        $path = $this->tmdb->findTitleLogoPath($title instanceof TVShow ? 'tv' : 'movie', (int) $title->tmdb_id);
        if (! $path) {
            return ['status' => self::NOT_FOUND, 'logo' => $current ?: null];
        }

        return $this->save($title, $current, $this->tmdb->downloadImage($path, 'w500', 'logo'));
    }

    /** @return array{status: string, logo: ?string} */
    private function save(Movie|TVShow $title, string $expected, ?string $stored): array
    {
        if (! $stored) {
            return ['status' => self::FAILED, 'logo' => $expected ?: null];
        }

        $updated = $title->newQuery()
            ->whereKey($title->getKey())
            ->where(fn ($query) => $expected === ''
                ? $query->whereNull('logo')->orWhere('logo', '')
                : $query->where('logo', $expected))
            ->update(['logo' => $stored]);

        if (! $updated) {
            return ['status' => self::CHANGED_BY_STAFF, 'logo' => $title->newQuery()->whereKey($title->getKey())->value('logo')];
        }

        $title->setAttribute('logo', $stored)->syncOriginalAttribute('logo');

        return ['status' => self::STORED, 'logo' => $stored];
    }
}
