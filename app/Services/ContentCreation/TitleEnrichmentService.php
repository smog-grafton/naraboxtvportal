<?php

namespace App\Services\ContentCreation;

use App\Jobs\EnrichTitleFromTmdb;
use App\Models\Actor;
use App\Models\Collection as TmdbCollection;
use App\Models\ContentEnrichment;
use App\Models\Crew;
use App\Models\Keyword;
use App\Models\Movie;
use App\Models\Trailer;
use App\Models\TVShow;
use App\Services\TelescopeImportService;
use App\Services\TmdbService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Slow TMDB work that used to run inside the Create click, now queued after
 * commit with a visible, independently retryable status:
 * artwork download, actor portraits, cast roles/order, crew, trailers,
 * keywords, collection and (for TV) seasons/episodes.
 *
 * Everything is fill-only and idempotent. Staff edits to metadata, cast and
 * genre membership (including removals) are never reverted.
 */
class TitleEnrichmentService
{
    private const PORTRAIT_LIMIT = 20;

    private const SCALARS = [
        'movie' => ['logo', 'imdb_id', 'original_title', 'tagline', 'status', 'homepage', 'popularity', 'vote_count', 'budget', 'revenue',
            'certificate', 'country', 'language', 'original_language', 'origin_country_code', 'production_country_codes',
            'production_companies', 'production_countries', 'duration', 'description'],
        'tv' => ['logo', 'imdb_id', 'original_title', 'status', 'homepage', 'popularity', 'vote_count', 'number_of_seasons', 'number_of_episodes',
            'certificate', 'country', 'language', 'original_language', 'origin_country_code', 'production_country_codes',
            'networks', 'production_companies', 'production_countries', 'duration', 'description'],
    ];

    public function __construct(
        private readonly TmdbTitleLookup $lookup,
        private readonly TmdbService $tmdb,
        private readonly TmdbSeasonImporter $seasons,
    ) {}

    public static function kindOf(Model $title): string
    {
        return $title instanceof TVShow ? 'tv' : 'movie';
    }

    /**
     * Record a pending enrichment and dispatch it after the surrounding
     * transaction commits. A manual retry resets the attempt counter.
     */
    public function queue(Movie|TVShow $title, array $options = [], bool $manual = false): ?ContentEnrichment
    {
        if (! $title->tmdb_id) {
            return null;
        }

        $enrichment = ContentEnrichment::query()->firstOrNew([
            'enrichable_type' => $title->getMorphClass(),
            'enrichable_id' => $title->getKey(),
            'provider' => 'tmdb',
        ]);

        if ($enrichment->exists && $enrichment->status === ContentEnrichment::STATUS_RUNNING && ! $manual) {
            return $enrichment;
        }

        $enrichment->forceFill([
            'tmdb_id' => (int) $title->tmdb_id,
            'status' => ContentEnrichment::STATUS_PENDING,
            'attempts' => $manual || ! $enrichment->exists ? 0 : (int) $enrichment->attempts,
            'last_error' => null,
            'options' => array_merge(['seasons' => $title instanceof TVShow], $options),
            'queued_at' => now(),
            'started_at' => null,
            'completed_at' => null,
        ])->save();

        EnrichTitleFromTmdb::dispatch($enrichment->id)->afterCommit();

        return $enrichment;
    }

    /** @return array<string, mixed> summary */
    public function run(ContentEnrichment $enrichment): array
    {
        $title = $enrichment->enrichable;
        if (! $title instanceof Movie && ! $title instanceof TVShow) {
            return ['skipped' => 'title_missing'];
        }
        if (! $title->tmdb_id || (int) $title->tmdb_id !== (int) $enrichment->tmdb_id) {
            // The TMDB ID was changed or cleared after queueing; a newer
            // enrichment will be queued for the new identity.
            return ['skipped' => 'tmdb_id_changed'];
        }

        $kind = self::kindOf($title);
        $data = $this->lookup->formatted($kind, (int) $title->tmdb_id);
        if ($data === null) {
            throw new RuntimeException('TMDB details are temporarily unavailable.');
        }

        $summary = [
            'filled' => $this->fillBlankScalars($title, $kind, $data),
            'artwork' => $this->storeArtwork($title),
        ];

        DB::transaction(function () use ($title, $data, &$summary): void {
            $summary['cast_roles'] = $this->applyCastRoles($title, (array) ($data['cast'] ?? []));
            $summary['crew'] = $this->upsertCrew($title, (array) ($data['crew'] ?? []));
            $summary['trailers'] = $this->upsertTrailers($title, (array) ($data['trailers'] ?? []));
            $summary['keywords'] = $this->upsertKeywords($title, (array) ($data['keywords'] ?? []));
            if ($title instanceof Movie) {
                $summary['collection'] = $this->linkCollection($title, $data['collection'] ?? null);
            }
        });

        $summary['portraits'] = $this->downloadPortraits($title, (array) ($data['cast'] ?? []));

        if ($title instanceof TVShow && ($enrichment->options['seasons'] ?? true)) {
            $summary['seasons'] = $this->seasons->import($title, (array) ($data['seasons'] ?? []));
        }

        return $summary;
    }

    /** @return array<int, string> */
    private function fillBlankScalars(Movie|TVShow $title, string $kind, array $data): array
    {
        $fill = [];
        foreach (self::SCALARS[$kind] as $field) {
            $value = $data[$field] ?? null;
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $current = $title->getAttribute($field);
            if ($current === null || $current === '' || $current === []) {
                $fill[$field] = $value;
            }
        }
        if ($title->release_date === null && ($date = TmdbTitleLookup::releaseDate($data['release_date'] ?? null))) {
            $fill['release_date'] = $date;
        }
        if ($fill !== []) {
            $title->forceFill($fill)->saveQuietly();
        }

        return array_keys($fill);
    }

    /**
     * Replace TMDB-hosted artwork URLs with stored copies, but only while the
     * field still holds that URL (compare-and-set), so artwork staff uploaded
     * meanwhile is never replaced.
     *
     * @return array<string, string>
     */
    private function storeArtwork(Movie|TVShow $title): array
    {
        $result = [];
        foreach (['thumbnail' => ['w500', 'poster'], 'backdrop' => ['w1280', 'backdrop'], 'logo' => ['w500', 'logo']] as $field => [$size, $type]) {
            $url = (string) $title->getAttribute($field);
            if (! str_contains($url, 'image.tmdb.org/')) {
                continue;
            }
            $stored = $this->tmdb->downloadImage($url, $size, $type);
            if (! $stored) {
                $result[$field] = 'kept_tmdb_url';

                continue;
            }
            $updated = $title->newQuery()->whereKey($title->getKey())->where($field, $url)->update([$field => $stored]);
            $result[$field] = $updated ? 'stored' : 'changed_by_staff';
            if ($updated) {
                $title->setAttribute($field, $stored)->syncOriginalAttribute($field);
            }
        }

        return $result;
    }

    /**
     * Fill role/order for actors already attached (by TMDB person ID). Cast
     * membership is never changed, so staff removals stick.
     */
    public function applyCastRoles(Movie|TVShow $title, array $cast): int
    {
        $byPerson = [];
        foreach ($cast as $index => $member) {
            $personId = (int) ($member['tmdb_id'] ?? 0);
            if ($personId > 0 && ! isset($byPerson[$personId])) {
                $byPerson[$personId] = [
                    'role' => trim((string) ($member['character'] ?? '')) ?: null,
                    'order' => (int) ($member['order'] ?? $index),
                ];
            }
        }
        if ($byPerson === []) {
            return 0;
        }

        $updated = 0;
        $attached = $title->actors()->whereIn('actors.tmdb_person_id', array_keys($byPerson))->get();
        foreach ($attached as $actor) {
            $wanted = $byPerson[(int) $actor->tmdb_person_id];
            $pivot = [];
            if (blank($actor->pivot->role) && $wanted['role'] !== null) {
                $pivot['role'] = $wanted['role'];
            }
            if ($actor->pivot->order === null || ((int) $actor->pivot->order === 0 && $wanted['order'] !== 0)) {
                $pivot['order'] = $wanted['order'];
            }
            if ($pivot !== []) {
                $title->actors()->updateExistingPivot($actor->id, $pivot);
                $updated++;
            }
        }

        return $updated;
    }

    private function upsertCrew(Movie|TVShow $title, array $crew): int
    {
        $count = 0;
        foreach ([
            'directors' => ['Director', 'Directing'],
            'writers' => [null, 'Writing'],
            'producers' => ['Producer', 'Production'],
        ] as $group => [$job, $department]) {
            foreach ((array) ($crew[$group] ?? []) as $person) {
                $personId = (int) ($person['tmdb_id'] ?? 0);
                $name = trim((string) ($person['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $jobName = $job ?? (string) ($person['job'] ?? 'Writer');
                $match = ['crewable_type' => $title->getMorphClass(), 'crewable_id' => $title->getKey(), 'job' => $jobName]
                    + ($personId > 0 ? ['tmdb_id' => $personId] : ['name' => $name]);
                $member = Crew::query()->firstOrNew($match);
                if (! $member->exists) {
                    $member->fill([
                        'name' => $name,
                        'department' => $department,
                        'profile_image' => $person['profile_path'] ?? null,
                        'order' => 0,
                    ])->save();
                    $count++;
                }
            }
        }

        return $count;
    }

    private function upsertTrailers(Movie|TVShow $title, array $trailers): int
    {
        $count = 0;
        $hasPrimary = Trailer::query()->where('trailerable_type', $title->getMorphClass())
            ->where('trailerable_id', $title->getKey())->where('is_primary', true)->exists();
        foreach ($trailers as $trailer) {
            $key = trim((string) ($trailer['key'] ?? ''));
            if ($key === '') {
                continue;
            }
            $row = Trailer::query()->firstOrNew([
                'trailerable_type' => $title->getMorphClass(),
                'trailerable_id' => $title->getKey(),
                'key' => $key,
            ]);
            if ($row->exists) {
                continue;
            }
            $row->fill([
                'tmdb_id' => $trailer['tmdb_id'] ?? null,
                'name' => $trailer['name'] ?? null,
                'site' => $trailer['site'] ?? null,
                'type' => $trailer['type'] ?? null,
                'size' => $trailer['size'] ?? null,
                'is_primary' => ! $hasPrimary,
                'is_active' => true,
            ])->save();
            $hasPrimary = true;
            $count++;
        }

        return $count;
    }

    private function upsertKeywords(Movie|TVShow $title, array $keywords): int
    {
        $existing = Keyword::query()->where('keywordable_type', $title->getMorphClass())
            ->where('keywordable_id', $title->getKey())->pluck('name')->map(fn ($name) => mb_strtolower((string) $name))->all();
        $count = 0;
        foreach (array_unique(array_filter(array_map(fn ($name) => trim((string) $name), $keywords))) as $name) {
            if (in_array(mb_strtolower($name), $existing, true)) {
                continue;
            }
            Keyword::query()->create([
                'keywordable_type' => $title->getMorphClass(),
                'keywordable_id' => $title->getKey(),
                'name' => $name,
            ]);
            $existing[] = mb_strtolower($name);
            $count++;
        }

        return $count;
    }

    private function linkCollection(Movie $movie, mixed $collection): bool
    {
        if ($movie->collection_id || ! is_array($collection) || empty($collection['id'])) {
            return false;
        }

        $row = TmdbCollection::query()->firstOrCreate(
            ['tmdb_id' => (int) $collection['id']],
            [
                'name' => (string) ($collection['name'] ?? 'Collection'),
                'poster_path' => $this->tmdb->getImageUrl($collection['poster_path'] ?? null),
                'backdrop_path' => $this->tmdb->getImageUrl($collection['backdrop_path'] ?? null),
            ],
        );
        $movie->forceFill(['collection_id' => $row->id])->saveQuietly();

        return true;
    }

    /** @return array{stored: int, failed: int} */
    private function downloadPortraits(Movie|TVShow $title, array $cast): array
    {
        $paths = [];
        foreach (array_slice($cast, 0, self::PORTRAIT_LIMIT) as $member) {
            if (($id = (int) ($member['tmdb_id'] ?? 0)) > 0 && filled($member['profile_path'] ?? null)) {
                $paths[$id] = (string) $member['profile_path'];
            }
        }
        $result = ['stored' => 0, 'failed' => 0];
        if ($paths === []) {
            return $result;
        }

        $actors = $title->actors()->whereIn('actors.tmdb_person_id', array_keys($paths))->get();
        foreach ($actors as $actor) {
            $current = (string) $actor->image;
            if ($current !== '' && ! TmdbCastResolver::isRawTmdbPath($current)) {
                continue;
            }
            $stored = $this->tmdb->downloadImage($paths[(int) $actor->tmdb_person_id], 'w500', 'actor');
            if ($stored) {
                // Compare-and-set: never replace a portrait staff set meanwhile.
                Actor::query()->whereKey($actor->id)->where('image', $current)->update(['image' => $stored]);
                $result['stored']++;
            } else {
                $result['failed']++;
            }
        }

        return $result;
    }

    public static function safeError(\Throwable $exception): string
    {
        return TelescopeImportService::safeError($exception->getMessage());
    }
}
