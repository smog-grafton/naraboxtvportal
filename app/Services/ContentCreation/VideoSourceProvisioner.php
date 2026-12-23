<?php

namespace App\Services\ContentCreation;

use App\Jobs\DispatchVideoSourceImport;
use App\Jobs\VerifyVideoSourcePlayback;
use App\Models\Episode;
use App\Models\Movie;
use App\Models\VideoSource;
use App\Services\Media\TelegramProcessingProfile;
use App\Services\Storage\StorageTargetRegistry;
use App\Services\TelescopeImportService;
use App\Support\Media\PublicHttpUrl;
use App\Support\Media\TelegramMessageLink;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One application action for creating a link-based video source.
 *
 * Used by the inline "first video source" on create, both video-source
 * relation managers, the episode quick action and (later) the importer.
 * It validates before writing, reserves exactly one source row inside the
 * caller's transaction and queues all external work after commit:
 *
 *  - telescope:            Telegram message → Teletyde (direct Telescope)
 *  - telescope_remote_url: public HTTP(S) URL → Teletyde remote fetch
 *  - url:                  directly playable URL → normal verification
 *
 * Legacy Tele-OB via NBX is intentionally not handled here.
 */
class VideoSourceProvisioner
{
    public const TYPES = ['telescope', 'telescope_remote_url', 'url'];

    public function __construct(
        private readonly TelescopeImportService $telescope,
        private readonly SourceDefaults $defaults,
    ) {}

    public static function handles(?string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    /**
     * Validate a request without writing anything. Errors are keyed by the
     * request field so callers can show them inline.
     *
     * @param  array<string, mixed>  $input  type, link|url, quality, format,
     *                                       storage_target|nbx_storage_target,
     *                                       processing_mode|processing, is_active, is_primary
     * @return array<string, mixed>
     */
    public function validate(Model $owner, array $input, bool $allowIgnoreDimensions = false): array
    {
        if (! $owner instanceof Movie && ! $owner instanceof Episode) {
            throw ValidationException::withMessages(['link' => 'Video sources can only be added to a movie or an explicitly selected episode.']);
        }
        if ($owner instanceof Movie && $owner->media_type === 'SERIES') {
            throw ValidationException::withMessages(['link' => 'Add episode links to an explicitly selected episode, not to a series placeholder.']);
        }

        $defaults = $this->defaults->forOwner($owner);
        $type = (string) ($input['type'] ?? $defaults['type']);
        if (! self::handles($type)) {
            throw ValidationException::withMessages(['type' => 'Choose Telescope, Remote URL or External URL.']);
        }

        $link = trim((string) ($input['link'] ?? $input['url'] ?? ''));
        if ($link === '') {
            throw ValidationException::withMessages(['link' => 'Paste the link for this video source.']);
        }

        if ($type === 'telescope') {
            if (! TelegramMessageLink::isValid($link)) {
                throw ValidationException::withMessages(['link' => 'Paste a Telegram message link, for example https://t.me/c/1234567890/45 or https://t.me/channel/45.']);
            }
            $link = (string) TelegramMessageLink::normalize($link);
        } else {
            if (TelegramMessageLink::looksLikeTelegram($link)) {
                throw ValidationException::withMessages(['link' => 'This is a Telegram link. Choose “Telescope — Direct Telegram Import” for Telegram messages.']);
            }
            if ($reason = PublicHttpUrl::rejectionReason($link)) {
                throw ValidationException::withMessages(['link' => $reason]);
            }
        }

        $quality = trim((string) ($input['quality'] ?? $defaults['quality']));
        $format = trim((string) ($input['format'] ?? $defaults['format']));
        if ($quality === '' || mb_strlen($quality) > 32 || $format === '' || mb_strlen($format) > 16) {
            throw ValidationException::withMessages(['quality' => 'Choose a quality and format.']);
        }

        $storageTarget = trim((string) ($input['storage_target'] ?? $input['nbx_storage_target'] ?? $defaults['storage_target'])) ?: 'auto';
        if ($type !== 'url' && ! array_key_exists($storageTarget, app(StorageTargetRegistry::class)->selectOptions())) {
            throw ValidationException::withMessages(['storage_target' => 'Select a configured storage destination.']);
        }

        $processing = null;
        if ($type !== 'url') {
            $processingInput = is_array($input['processing'] ?? null) ? $input['processing'] : [];
            // Remote URLs default to Direct Transfer unless the owner's own
            // defaults were saved for Remote URL; a Telegram preset from the
            // template is never applied to them implicitly.
            $defaultMode = $type === 'telescope_remote_url' && $defaults['type'] !== 'telescope_remote_url'
                ? 'direct_transfer'
                : $defaults['processing_mode'];
            $processingInput['mode'] = (string) ($input['processing_mode'] ?? $processingInput['mode'] ?? $defaultMode);
            if ($type === 'telescope' && $processingInput['mode'] === 'direct_transfer') {
                throw ValidationException::withMessages(['processing_mode' => 'Direct Transfer is only available for Remote URL imports.']);
            }
            // A fresh import never inherits "ignore display dimensions" from a
            // template or default. Only an explicit operator choice keeps it.
            if (! $allowIgnoreDimensions) {
                $processingInput['ignore_dimensions'] = false;
            }
            // Presets derive RF from the canonical mapping unless an operator
            // explicitly supplied one in the full source form.
            if (! array_key_exists('rf', $processingInput) || $processingInput['rf'] === null || $processingInput['rf'] === '') {
                unset($processingInput['rf']);
            }
            $processingInput = array_filter($processingInput, fn ($value) => $value !== null && $value !== '');
            try {
                $processing = TelegramProcessingProfile::normalize($processingInput);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages(['processing_mode' => 'The processing settings are not valid for Teletyde.']);
            }
        }

        return [
            'type' => $type,
            'link' => $link,
            'quality' => $quality,
            'format' => $format,
            'storage_target' => $storageTarget,
            'processing' => $processing,
            'is_active' => (bool) ($input['is_active'] ?? true),
            'is_primary' => (bool) ($input['is_primary'] ?? false),
        ];
    }

    /**
     * Reserve one source row and queue its external work after commit.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context  created_via, submission_key
     */
    public function reserve(Model $owner, array $input, array $context = [], bool $allowIgnoreDimensions = false): VideoSource
    {
        $spec = $this->validate($owner, $input, $allowIgnoreDimensions);
        $assetType = $owner instanceof Episode ? 'episode' : 'movie';
        $submissionKey = isset($context['submission_key']) ? Str::limit((string) $context['submission_key'], 64, '') : null;
        $extraMetadata = array_filter([
            'created_via' => $context['created_via'] ?? null,
            'submission_key' => $submissionKey,
            'requested_by' => isset($context['requested_by']) ? (int) $context['requested_by'] : null,
        ], fn ($value) => $value !== null);

        return DB::transaction(function () use ($owner, $spec, $assetType, $submissionKey, $extraMetadata): VideoSource {
            // One logical import per submission: a replayed request returns
            // the row it already reserved instead of creating another.
            if ($submissionKey !== null) {
                $existing = VideoSource::query()
                    ->where('sourceable_type', $owner::class)
                    ->where('sourceable_id', $owner->getKey())
                    ->where('metadata->submission_key', $submissionKey)
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    return $existing;
                }
            }

            if ($spec['type'] === 'url') {
                return $this->reserveDirectUrl($owner, $spec, $extraMetadata);
            }

            $data = [
                'url' => $spec['link'],
                'quality' => $spec['quality'],
                'format' => $spec['format'],
                'nbx_storage_target' => $spec['storage_target'],
                'processing' => $spec['processing'],
                'is_active' => $spec['is_active'],
                'is_primary' => $spec['is_primary'],
            ];
            $source = $spec['type'] === 'telescope'
                ? $this->telescope->reserveTelegram($owner, $data, $assetType)
                : $this->telescope->reserveRemoteUrl($owner, $data, $assetType);
            if ($extraMetadata !== []) {
                $source->update(['metadata' => array_merge((array) $source->metadata, $extraMetadata)]);
            }

            DispatchVideoSourceImport::dispatch($source->id, (string) data_get($source->metadata, 'dispatch.operation_id'))
                ->afterCommit();

            return $source->fresh();
        });
    }

    /** @param  array<string, mixed>  $spec */
    private function reserveDirectUrl(Model $owner, array $spec, array $extraMetadata): VideoSource
    {
        $operationId = (string) Str::uuid();
        $source = $owner->videoSources()->create([
            'type' => 'url',
            'url' => $spec['link'],
            'file_path' => null,
            'quality' => $spec['quality'],
            'format' => $spec['format'],
            'file_size' => null,
            'duration_seconds' => null,
            'is_primary' => $spec['is_primary'],
            // Inactive (so neither downloadable nor publishable) until the
            // existing health checker verifies the URL after commit.
            'is_active' => false,
            'metadata' => array_merge($extraMetadata, [
                'requested_active' => $spec['is_active'],
                'requested_primary' => $spec['is_primary'],
                'verification' => [
                    'status' => 'pending',
                    'operation_id' => $operationId,
                    'queued_at' => now()->toIso8601String(),
                ],
                'last_message' => 'Waiting for playback verification.',
            ]),
        ]);

        VerifyVideoSourcePlayback::dispatch($source->id, $operationId)->afterCommit();

        return $source;
    }
}
