<?php

namespace App\Services\ContentCreation;

use App\Models\Movie;
use App\Models\TVShow;
use Illuminate\Database\Eloquent\Model;

/**
 * The shared application action behind fast title creation.
 *
 * Filament's create pages persist the record and its relationships inside a
 * database transaction; this service then (in the same transaction) records
 * the template and source-defaults snapshot, keeps the TV category marker,
 * reserves the optional first video source and queues TMDB enrichment. All
 * network work (Teletyde dispatch, TMDB enrichment, playback verification)
 * is dispatched only after commit.
 */
class TitleCreationService
{
    public function __construct(
        private readonly DuplicateTitleGuard $duplicates,
        private readonly VideoSourceProvisioner $sources,
        private readonly TitleEnrichmentService $enrichment,
        private readonly TmdbTitleLookup $lookup,
        private readonly SourceDefaults $sourceDefaults,
    ) {}

    /**
     * Run a record-creating callback unless kind + TMDB ID + VJ already
     * exists. A unique-index race is converted into the same duplicate
     * result so the caller can link to the existing record.
     *
     * @template T of Model
     *
     * @param  callable(): T  $create
     * @return T
     *
     * @throws DuplicateTitleException
     */
    public function createUnlessDuplicate(string $kind, mixed $tmdbId, mixed $vjId, callable $create): Model
    {
        if ($existing = $this->duplicates->find($kind, $tmdbId, $vjId)) {
            throw new DuplicateTitleException($existing);
        }

        try {
            return $create();
        } catch (\Throwable $exception) {
            if ($this->duplicates->isDuplicateViolation($exception) && ($existing = $this->duplicates->find($kind, $tmdbId, $vjId))) {
                throw new DuplicateTitleException($existing);
            }

            throw $exception;
        }
    }

    /**
     * @param  array{
     *     template?: ResolvedTemplate|null,
     *     source_settings?: array<string, mixed>,
     *     first_source?: array<string, mixed>|null,
     *     submission_key?: string|null,
     *     actor_id?: int|null,
     * }  $context
     */
    public function finalizeCreated(Movie|TVShow $title, array $context = []): TitleCreationResult
    {
        $kind = $title instanceof TVShow ? 'tv' : 'movie';
        $template = $context['template'] ?? null;

        $snapshot = $this->sourceDefaults->validSnapshot($this->snapshotInput($context['source_settings'] ?? []))
            ?? TemplateSettings::sourceSnapshot($template?->settings ?? TemplateSettings::base($kind));

        $title->forceFill([
            'content_template_id' => $template?->templateId,
            'source_defaults' => $snapshot,
        ])->saveQuietly();

        if ($title instanceof TVShow && $title->category_id) {
            // The primary category doubles as the VJ Translated marker in the
            // categories pivot (used by category listings); never duplicated.
            $title->categories()->syncWithoutDetaching([(int) $title->category_id]);
        }

        if ($title->tmdb_id && ($cached = $this->lookup->cachedFormatted($kind, (int) $title->tmdb_id))) {
            $this->enrichment->applyCastRoles($title, (array) ($cached['cast'] ?? []));
        }

        $source = null;
        $firstSource = $context['first_source'] ?? null;
        if ($title instanceof Movie && is_array($firstSource) && filled($firstSource['link'] ?? null)) {
            $source = $this->sources->reserve($title, $firstSource, [
                'created_via' => 'title_create',
                'submission_key' => $context['submission_key'] ?? null,
                'requested_by' => $context['actor_id'] ?? null,
            ]);
        }

        $enrichment = $this->enrichment->queue($title);

        return new TitleCreationResult($title, $source, $enrichment);
    }

    /** @param  array<string, mixed>  $settings */
    private function snapshotInput(array $settings): array
    {
        return [
            'type' => $settings['type'] ?? $settings['source_type'] ?? null,
            'quality' => $settings['quality'] ?? $settings['source_quality'] ?? null,
            'format' => $settings['format'] ?? $settings['source_format'] ?? null,
            'storage_target' => $settings['storage_target'] ?? $settings['source_storage_target'] ?? null,
            'processing_mode' => $settings['processing_mode'] ?? $settings['source_processing_mode'] ?? null,
        ];
    }
}
