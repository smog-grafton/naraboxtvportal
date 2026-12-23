<?php

namespace App\Services\ContentCreation;

use App\Models\Episode;
use App\Models\Season;
use App\Models\TVShow;
use App\Services\TmdbService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Idempotent, fill-only TMDB season/episode import.
 *
 * Existing seasons and episodes are matched by number and only blank
 * metadata is filled; media, sources, publication state and hand edits are
 * never overwritten. New episodes start inactive and awaiting a source,
 * explicitly, because the Episode model only applies that default while a
 * Filament request is being served (queued imports would otherwise create
 * active episodes). Specials (season 0) are skipped unless requested.
 */
class TmdbSeasonImporter
{
    public function __construct(
        private readonly TmdbTitleLookup $lookup,
        private readonly LegacySeriesPlaceholder $placeholders,
        private readonly TmdbService $tmdb,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>|null  $seasonList  TMDB `seasons` summary; fetched when null
     * @param  array<int, int>|null  $onlySeasons  limit to these season numbers
     * @return array{seasons_created: int, seasons_filled: int, episodes_created: int, episodes_filled: int, specials_skipped: int, failed_seasons: array<int, int>}
     */
    public function import(TVShow $show, ?array $seasonList = null, bool $includeSpecials = false, ?array $onlySeasons = null): array
    {
        $summary = [
            'seasons_created' => 0,
            'seasons_filled' => 0,
            'episodes_created' => 0,
            'episodes_filled' => 0,
            'specials_skipped' => 0,
            'failed_seasons' => [],
        ];

        if (! $show->tmdb_id) {
            return $summary;
        }

        if ($seasonList === null) {
            $seasonList = (array) ($this->lookup->formatted('tv', (int) $show->tmdb_id)['seasons'] ?? []);
        }

        $placeholder = null;
        foreach ($seasonList as $seasonData) {
            $number = (int) ($seasonData['season_number'] ?? -1);
            if ($number < 0 || ($onlySeasons !== null && ! in_array($number, $onlySeasons, true))) {
                continue;
            }
            if ($number === 0 && ! $includeSpecials) {
                $summary['specials_skipped']++;

                continue;
            }

            // Network work stays outside the write transaction.
            $details = $this->lookup->season((int) $show->tmdb_id, $number);
            if ($details === null) {
                $summary['failed_seasons'][] = $number;

                continue;
            }

            $placeholder ??= $this->placeholders->forShow($show);

            DB::transaction(function () use ($show, $placeholder, $number, $seasonData, $details, &$summary): void {
                [$season, $created] = $this->season($show, $placeholder->id, $number, $seasonData, $details);
                if ($created) {
                    $summary['seasons_created']++;
                } elseif ($season->wasChanged()) {
                    $summary['seasons_filled']++;
                }

                foreach ((array) ($details['episodes'] ?? []) as $episodeData) {
                    $result = $this->episode($show, $season, (array) $episodeData);
                    if ($result !== null) {
                        $summary[$result]++;
                    }
                }
            });
        }

        return $summary;
    }

    /** @return array{0: Season, 1: bool} */
    private function season(TVShow $show, int $placeholderId, int $number, array $listed, array $details): array
    {
        $title = trim((string) ($details['name'] ?? $listed['name'] ?? '')) ?: 'Season '.$number;
        $description = trim((string) ($details['overview'] ?? $listed['overview'] ?? '')) ?: null;
        $airDate = TmdbTitleLookup::releaseDate($details['air_date'] ?? $listed['air_date'] ?? null);

        $season = Season::query()->where('tv_show_id', $show->id)->where('number', $number)->lockForUpdate()->first();
        if ($season === null) {
            try {
                $season = Season::query()->create([
                    'tv_show_id' => $show->id,
                    'media_id' => $placeholderId,
                    'number' => $number,
                    'title' => $title,
                    'description' => $description,
                    'air_date' => $airDate,
                ]);

                return [$season, true];
            } catch (UniqueConstraintViolationException) {
                $season = Season::query()->where('tv_show_id', $show->id)->where('number', $number)->firstOrFail();
            }
        }

        $fill = [];
        if (blank($season->title)) {
            $fill['title'] = $title;
        }
        if (blank($season->description) && $description !== null) {
            $fill['description'] = $description;
        }
        if ($season->air_date === null && $airDate !== null) {
            $fill['air_date'] = $airDate;
        }
        if (! $season->media_id) {
            $fill['media_id'] = $placeholderId;
        }
        if ($fill !== []) {
            $season->forceFill($fill)->save();
        }

        return [$season, false];
    }

    /** @return 'episodes_created'|'episodes_filled'|null */
    private function episode(TVShow $show, Season $season, array $data): ?string
    {
        $number = (int) ($data['episode_number'] ?? 0);
        if ($number < 1) {
            return null;
        }

        $metadata = [
            'title' => trim((string) ($data['name'] ?? '')) ?: 'Episode '.$number,
            'description' => trim((string) ($data['overview'] ?? '')) ?: null,
            'thumbnail' => $this->tmdb->getImageUrl($data['still_path'] ?? null),
            'duration' => ! empty($data['runtime']) ? $this->tmdb->formatRuntime((int) $data['runtime']) : null,
            'release_date' => TmdbTitleLookup::releaseDate($data['air_date'] ?? null),
        ];

        $episode = Episode::query()->where('season_id', $season->id)->where('number', $number)->first();
        if ($episode === null) {
            $episode = new Episode;
            $episode->forceFill($metadata + [
                'season_id' => $season->id,
                'number' => $number,
                'download_enabled' => $show->download_enabled ?? true,
                'is_active' => false,
                'publication_status' => 'awaiting_source',
                'editorial_status' => 'approved',
                'submission_origin' => 'administrator',
            ]);
            try {
                $episode->save();

                return 'episodes_created';
            } catch (UniqueConstraintViolationException) {
                $episode = Episode::query()->where('season_id', $season->id)->where('number', $number)->firstOrFail();
            }
        }

        $fill = [];
        foreach ($metadata as $field => $value) {
            if ($value !== null && blank($episode->getAttribute($field))) {
                $fill[$field] = $value;
            }
        }
        if ($fill === []) {
            return null;
        }
        $episode->forceFill($fill)->save();

        return 'episodes_filled';
    }
}
