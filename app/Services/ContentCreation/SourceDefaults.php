<?php

namespace App\Services\ContentCreation;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\TVShow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Source settings for a new video source on an existing owner:
 * the title's own validated snapshot, else its VJ's effective default
 * template, else the base Standard. Episodes inherit their show's settings
 * through their season. Existing sources are never rewritten from this.
 */
class SourceDefaults
{
    public function __construct(private readonly ContentTemplateService $templates) {}

    /** @return array{type: string, quality: string, format: string, storage_target: string, processing_mode: string} */
    public function forOwner(?Model $owner): array
    {
        $title = match (true) {
            $owner instanceof Episode => $owner->season?->tvShow,
            $owner instanceof Movie, $owner instanceof TVShow => $owner,
            default => null,
        };
        $kind = $title instanceof TVShow ? 'tv' : 'movie';

        if ($title && is_array($title->source_defaults) && ($snapshot = $this->validSnapshot($title->source_defaults)) !== null) {
            return $snapshot;
        }

        if ($title?->vj_id) {
            return TemplateSettings::sourceSnapshot($this->templates->effectiveDefault((int) $title->vj_id, $kind)->settings);
        }

        return TemplateSettings::sourceSnapshot(TemplateSettings::base($kind));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array{type: string, quality: string, format: string, storage_target: string, processing_mode: string}|null
     */
    public function validSnapshot(array $snapshot): ?array
    {
        try {
            $settings = TemplateSettings::validate([
                'source_type' => $snapshot['type'] ?? null,
                'source_quality' => $snapshot['quality'] ?? null,
                'source_format' => $snapshot['format'] ?? null,
                'source_storage_target' => $snapshot['storage_target'] ?? null,
                'source_processing_mode' => $snapshot['processing_mode'] ?? null,
            ], 'movie');
        } catch (ValidationException) {
            return null;
        }

        return TemplateSettings::sourceSnapshot($settings);
    }
}
