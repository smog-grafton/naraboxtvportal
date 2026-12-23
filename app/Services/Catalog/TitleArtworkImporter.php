<?php

namespace App\Services\Catalog;

use App\Models\Movie;
use App\Models\Trailer;
use App\Models\TVShow;
use App\Services\ContentCreation\TmdbTitleLookup;
use App\Services\TmdbService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everything a title needs to look finished on TV, web and mobile, taken
 * from TMDB: the title logo, poster and backdrop (copied into the public
 * storage target, never hot-linked) and the trailer.
 *
 * Fill-only and safe to run any number of times: artwork staff uploaded is
 * never replaced (compare-and-set writes), trailers are only added to titles
 * that have none.
 */
class TitleArtworkImporter
{
    public const ONLY_ALL = 'all';

    public const ONLY_LOGOS = 'logos';

    public const ONLY_TRAILERS = 'trailers';

    /** Poster/backdrop fields and the TMDB size/type they are stored with. */
    private const ARTWORK = [
        'thumbnail' => ['w500', 'poster'],
        'backdrop' => ['w1280', 'backdrop'],
    ];

    public function __construct(
        private readonly TitleLogoImporter $logos,
        private readonly TmdbTitleLookup $lookup,
        private readonly TmdbService $tmdb,
    ) {}

    /** A blank value or one still pointing at TMDB's image server. */
    public static function needsStoring(?string $value): bool
    {
        $value = trim((string) $value);

        return $value === '' || str_contains($value, 'image.tmdb.org/');
    }

    public static function hasTrailer(Movie|TVShow $title): bool
    {
        return Trailer::query()
            ->where('trailerable_type', $title->getMorphClass())
            ->where('trailerable_id', $title->getKey())
            ->where('is_active', true)
            ->exists();
    }

    /** True when the title has a TMDB ID and is missing any artwork or its trailer. */
    public static function needsImport(Movie|TVShow $title, string $only = self::ONLY_ALL): bool
    {
        if (! $title->tmdb_id) {
            return false;
        }
        if ($only !== self::ONLY_TRAILERS) {
            foreach (['logo', 'thumbnail', 'backdrop'] as $field) {
                if (self::needsStoring($title->getAttribute($field))) {
                    return true;
                }
            }
        }

        return $only !== self::ONLY_LOGOS && ! self::hasTrailer($title);
    }

    /**
     * Titles with a TMDB ID that are missing something, as a query
     * (newest first, so freshly added titles are fixed first).
     */
    public static function missingQuery(string $modelClass, string $only = self::ONLY_ALL): Builder
    {
        /** @var Builder $query */
        $query = $modelClass::query()->whereNotNull('tmdb_id')->where('tmdb_id', '>', 0);
        $morph = (new $modelClass)->getMorphClass();
        $table = (new $modelClass)->getTable();

        $artwork = function (Builder $q): void {
            foreach (['logo', 'thumbnail', 'backdrop'] as $field) {
                $q->orWhereNull($field)->orWhere($field, '')->orWhere($field, 'like', '%image.tmdb.org/%');
            }
        };
        $noTrailer = fn (Builder $q) => $q->whereNotExists(fn ($sub) => $sub->selectRaw('1')->from('trailers')
            ->where('trailers.trailerable_type', $morph)
            ->whereColumn('trailers.trailerable_id', $table.'.id')
            ->where('trailers.is_active', true));

        return $query
            ->where(function (Builder $q) use ($only, $artwork, $noTrailer): void {
                if ($only !== self::ONLY_TRAILERS) {
                    $q->orWhere($artwork);
                }
                if ($only !== self::ONLY_LOGOS) {
                    $q->orWhere($noTrailer);
                }
            })
            ->orderByDesc('id');
    }

    /**
     * @return array{logo: string, artwork: array<string, string>, trailers: string}
     */
    public function import(Movie|TVShow $title, string $only = self::ONLY_ALL): array
    {
        $summary = ['logo' => 'skipped', 'artwork' => [], 'trailers' => 'skipped'];
        if (! $title->tmdb_id) {
            return ['logo' => TitleLogoImporter::NO_TMDB_ID, 'artwork' => [], 'trailers' => 'no_tmdb_id'];
        }

        $kind = $title instanceof TVShow ? 'tv' : 'movie';
        $wantsArtwork = $only !== self::ONLY_TRAILERS;
        $wantsTrailer = $only !== self::ONLY_LOGOS && ! self::hasTrailer($title);
        $wantsDetails = $wantsTrailer || ($wantsArtwork && (blank($title->thumbnail) || blank($title->backdrop)));
        // One cached TMDB call covers blank posters/backdrops and trailers.
        $data = $wantsDetails ? $this->lookup->formatted($kind, (int) $title->tmdb_id) : null;

        if ($wantsArtwork) {
            $summary['artwork'] = $this->storeArtwork($title, $data);
            $summary['logo'] = $this->logos->import($title)['status'];
        }
        if ($only !== self::ONLY_LOGOS) {
            $summary['trailers'] = $wantsTrailer ? $this->addTrailers($title, $kind, $data) : 'kept';
        }

        return $summary;
    }

    /** @return array<string, string> */
    private function storeArtwork(Movie|TVShow $title, ?array $data): array
    {
        $result = [];
        foreach (self::ARTWORK as $field => [$size, $type]) {
            $current = trim((string) $title->getAttribute($field));
            $source = $current !== '' ? $current : trim((string) ($data[$field] ?? ''));
            if (! str_contains($source, 'image.tmdb.org/')) {
                $result[$field] = $current !== '' ? 'kept' : 'not_found';

                continue;
            }

            // A blank field gets at least the TMDB URL if the copy fails, so
            // the title is never shown without artwork.
            $stored = $this->tmdb->downloadImage($source, $size, $type) ?: ($current === '' ? $source : null);
            if ($stored === null) {
                $result[$field] = 'failed';

                continue;
            }

            $updated = $title->newQuery()->whereKey($title->getKey())
                ->where(fn ($q) => $current === ''
                    ? $q->whereNull($field)->orWhere($field, '')
                    : $q->where($field, $current))
                ->update([$field => $stored]);
            $result[$field] = $updated ? ($stored === $source ? 'linked' : 'stored') : 'changed_by_staff';
            if ($updated) {
                $title->setAttribute($field, $stored)->syncOriginalAttribute($field);
            }
        }

        return $result;
    }

    private function addTrailers(Movie|TVShow $title, string $kind, ?array $data): string
    {
        if ($data === null) {
            return 'tmdb_unavailable';
        }

        $videos = array_values((array) ($data['trailers'] ?? []));
        if ($videos === []) {
            // No official "Trailer": a YouTube teaser is the next best thing.
            $raw = $this->lookup->details($kind, (int) $title->tmdb_id);
            foreach ((array) ($raw['videos']['results'] ?? []) as $video) {
                if (($video['site'] ?? null) === 'YouTube' && ($video['type'] ?? null) === 'Teaser' && filled($video['key'] ?? null)) {
                    $videos[] = [
                        'tmdb_id' => $video['id'] ?? null, 'key' => $video['key'], 'name' => $video['name'] ?? 'Teaser',
                        'site' => 'YouTube', 'type' => 'Teaser', 'size' => $video['size'] ?? null,
                    ];
                }
            }
        }
        if ($videos === []) {
            return 'not_found';
        }

        $added = 0;
        $hasPrimary = Trailer::query()->where('trailerable_type', $title->getMorphClass())
            ->where('trailerable_id', $title->getKey())->where('is_primary', true)->exists();
        foreach (array_slice($videos, 0, 5) as $video) {
            $key = trim((string) ($video['key'] ?? ''));
            if ($key === '') {
                continue;
            }
            $row = Trailer::query()->firstOrNew([
                'trailerable_type' => $title->getMorphClass(),
                'trailerable_id' => $title->getKey(),
                'key' => $key,
            ]);
            if ($row->exists) {
                // A trailer staff switched off stays off.
                continue;
            }
            $row->fill([
                'tmdb_id' => $video['tmdb_id'] ?? null,
                'name' => trim((string) ($video['name'] ?? '')) ?: (($video['type'] ?? 'Trailer') === 'Teaser' ? 'Teaser' : 'Trailer'),
                'site' => $video['site'] ?? 'YouTube',
                'type' => $video['type'] ?? 'Trailer',
                'size' => $video['size'] ?? null,
                'is_primary' => ! $hasPrimary,
                'is_active' => true,
            ])->save();
            $hasPrimary = true;
            $added++;
        }

        return $added > 0 ? "added_{$added}" : 'kept';
    }
}
