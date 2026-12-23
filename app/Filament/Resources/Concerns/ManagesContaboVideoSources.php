<?php

namespace App\Filament\Resources\Concerns;

use App\Jobs\FetchVideoFromUrlJob;
use App\Models\VideoSource;
use App\Services\ContaboObjectStorageService;
use App\Services\MediaSourceSelectionService;
use App\Services\NbxVideoSourceService;
use App\Services\Storage\AutomaticStorageSelector;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

trait ManagesContaboVideoSources
{
    private function createOrUpdateContaboObjectStorageSource(?VideoSource $record, array $data, string $assetType): VideoSource
    {
        $owner = $this->getOwnerRecord();
        $requestedTargetKey = (string) ($data['nbx_storage_target'] ?? $record?->storage_target_key ?? 'auto');
        $expectedBytes = isset($data['file_size']) ? (int) $data['file_size'] : 0;
        $resolution = app(AutomaticStorageSelector::class)->resolve($requestedTargetKey, $expectedBytes);
        $resolvedTargetKey = $resolution['target']->key;
        $service = app(ContaboObjectStorageService::class)->forTarget($resolvedTargetKey);
        $remoteUrl = trim((string) ($data['url'] ?? ''));
        $uploadPath = $this->normalizeContaboUploadState($data['file_path'] ?? $record?->file_path ?? '');
        $publicUrl = '';
        $objectKey = null;
        $fileSize = isset($data['file_size']) ? (int) $data['file_size'] : null;
        $inspection = [];
        $sourceMode = 'update_only';

        if ($remoteUrl !== '') {
            if ($service->isContaboPublicUrl($remoteUrl)) {
                $result = $service->validateExistingObject($remoteUrl);
                if (! ($result['ok'] ?? false)) {
                    throw new \RuntimeException((string) ($result['error'] ?? 'Existing object validation failed.'));
                }
                $publicUrl = (string) $result['public_url'];
                $objectKey = isset($result['key']) ? (string) $result['key'] : null;
                $fileSize = isset($result['file_size']) ? (int) $result['file_size'] : $fileSize;
                $inspection = is_array($result['inspection'] ?? null) ? $result['inspection'] : [];
                $sourceMode = 'direct_url';
            } else {
                return $this->queueContaboRemoteFetch($record, $remoteUrl, $data, $assetType, $service);
            }
        } elseif ($uploadPath !== '') {
            if ($this->isRemoteVideoPath($uploadPath)) {
                if ($service->isContaboPublicUrl($uploadPath)) {
                    $result = $service->validateExistingObject($uploadPath);
                    if (! ($result['ok'] ?? false)) {
                        throw new \RuntimeException((string) ($result['error'] ?? 'Existing object validation failed.'));
                    }
                    $publicUrl = (string) $result['public_url'];
                    $objectKey = isset($result['key']) ? (string) $result['key'] : null;
                    $fileSize = isset($result['file_size']) ? (int) $result['file_size'] : $fileSize;
                    $inspection = is_array($result['inspection'] ?? null) ? $result['inspection'] : [];
                    $sourceMode = 'direct_url';
                } else {
                    return $this->queueContaboRemoteFetch($record, $uploadPath, $data, $assetType, $service);
                }
            } elseif ($this->contaboObjectExists($uploadPath, $service)) {
                $objectKey = $service->normalizeKey($uploadPath);
                $publicUrl = $service->publicUrl($objectKey);
                $result = $service->validateExistingObject($publicUrl);
                if (! ($result['ok'] ?? false)) {
                    throw new \RuntimeException((string) ($result['error'] ?? 'Existing object validation failed.'));
                }
                $fileSize = isset($result['file_size']) ? (int) $result['file_size'] : $fileSize;
                $inspection = is_array($result['inspection'] ?? null) ? $result['inspection'] : [];
                $sourceMode = 'upload';
            } elseif (Storage::disk('public')->exists($uploadPath)) {
                $sourceMode = 'upload';
                $result = $this->copyPublicUploadToObjectStorage($uploadPath, $service, $owner, $assetType, $data);

                if (! ($result['ok'] ?? false)) {
                    throw new \RuntimeException((string) ($result['error'] ?? 'Object-storage upload failed.'));
                }

                Storage::disk('public')->delete($uploadPath);

                $publicUrl = (string) ($result['public_url'] ?? '');
                $objectKey = isset($result['key']) ? (string) $result['key'] : null;
                $fileSize = isset($result['file_size']) ? (int) $result['file_size'] : $fileSize;
                $inspection = is_array($result['inspection'] ?? null) ? $result['inspection'] : [];
            } else {
                throw new \RuntimeException('The uploaded file could not be found on the selected object storage target or public disk.');
            }
        } elseif ($record) {
            $recordMetadata = (array) ($record->metadata ?? []);
            $publicUrl = (string) ($recordMetadata['public_url'] ?? $record->url ?? $record->file_path ?? '');
            $objectKey = isset($recordMetadata['object_key']) ? (string) $recordMetadata['object_key'] : $service->objectKeyFromPublicUrl($publicUrl);
        }

        if ($publicUrl === '') {
            throw new \RuntimeException('Add an object-storage public URL, a remote URL to fetch, or a video file to upload.');
        }

        $resolvedFormat = (string) ($data['format'] ?? '');
        if ($resolvedFormat === '' || $resolvedFormat === 'auto') {
            $resolvedFormat = pathinfo((string) parse_url($publicUrl, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'mp4';
        }

        $metadata = array_merge((array) ($record?->metadata ?? []), (array) ($data['metadata'] ?? []), [
            'provider' => $service->target()->provider,
            'fetch_status' => 'completed',
            'fetch_mode' => $sourceMode,
            'storage_target' => 'object_storage',
            'storage_target_key' => $service->targetKey(),
            'storage_target_label' => $service->target()->label,
            'last_message' => 'Video source stored on '.$service->target()->label.'.',
            'source_url' => $remoteUrl !== '' ? $remoteUrl : null,
            'object_key' => $objectKey,
            'bucket' => $service->bucket(),
            'endpoint' => $service->endpoint(),
            'requested_active' => (bool) ($data['is_active'] ?? true),
            'public_url' => $publicUrl,
            'download_url' => $publicUrl,
            'mp4_url' => $publicUrl,
            'playback_type' => strtolower($resolvedFormat) === 'm3u8' ? 'hls' : 'mp4',
            'last_synced_at' => now()->toDateTimeString(),
        ]);
        if ($inspection !== []) {
            $metadata['media_validation'] = $inspection;
            $metadata['media_validation_status'] = 'passed';
        } elseif ($sourceMode !== 'update_only') {
            $metadata['media_validation'] = null;
            $metadata['media_validation_status'] = 'skipped';
        }

        $payload = [
            'type' => 'contabo_object_storage',
            'url' => $publicUrl,
            'file_path' => $publicUrl,
            'quality' => (string) ($data['quality'] ?? $record?->quality ?? 'auto'),
            'format' => strtolower($resolvedFormat),
            'media_role' => strtolower($resolvedFormat) === 'm3u8' ? 'hls_master' : 'playback_progressive',
            'server_key' => $service->target()->provider === 'cloudflare_r2' ? 'r2' : 'contabo',
            'source_group' => 'contabo:'.$owner::class.':'.$owner->id,
            'quality_label' => strtolower($resolvedFormat) === 'm3u8' ? 'auto' : (string) ($data['quality'] ?? $record?->quality ?? 'auto'),
            'file_size' => $fileSize ?: $record?->file_size,
            'duration_seconds' => isset($inspection['duration_seconds'])
                ? (int) round((float) $inspection['duration_seconds'])
                : ($data['duration_seconds'] ?? $record?->duration_seconds),
            'is_primary' => (bool) ($data['is_primary'] ?? $record?->is_primary ?? false),
            'is_active' => (bool) ($data['is_active'] ?? true),
            'storage_disk' => $service->diskName(),
            'storage_bucket' => $service->bucket(),
            'storage_object_key' => $objectKey,
            'storage_target_key' => $service->targetKey(),
            'metadata' => $metadata,
        ];
        if ($inspection !== []) {
            $payload = array_merge($payload, [
                'health_status' => 'healthy',
                'last_health_check_at' => now(),
                'last_health_error' => null,
                'consecutive_failures' => 0,
                'verified_at' => now(),
            ]);
        } elseif ($sourceMode !== 'update_only') {
            $payload = array_merge($payload, [
                'health_status' => 'unknown',
                'last_health_check_at' => null,
                'last_health_error' => null,
                'consecutive_failures' => 0,
                'verified_at' => null,
            ]);
        }

        if ($record) {
            $record->update($payload);

            $source = $this->syncPlaybackReadiness($record->fresh());
            $this->registerContaboSourceWithNbx($source);

            return $source;
        }

        $source = $this->syncPlaybackReadiness($owner->videoSources()->create($payload));
        $this->registerContaboSourceWithNbx($source);

        return $source;
    }

    private function queueContaboRemoteFetch(
        ?VideoSource $record,
        string $remoteUrl,
        array $data,
        string $assetType,
        ContaboObjectStorageService $service
    ): VideoSource {
        $owner = $this->getOwnerRecord();
        $quality = (string) ($data['quality'] ?? $record?->quality ?? 'auto');
        $format = (string) ($data['format'] ?? $record?->format ?? 'mp4');
        $metadata = array_merge((array) ($record?->metadata ?? []), (array) ($data['metadata'] ?? []), [
            'provider' => $service->target()->provider,
            'fetch_status' => 'queued',
            'fetch_mode' => 'queue',
            'storage_target' => 'object_storage',
            'storage_target_key' => $service->targetKey(),
            'storage_target_label' => $service->target()->label,
            'last_message' => $service->target()->label.' fetch queued.',
            'source_url' => $remoteUrl,
            'bucket' => $service->bucket(),
            'endpoint' => $service->endpoint(),
            'queued_at' => now()->toDateTimeString(),
            'last_synced_at' => now()->toDateTimeString(),
        ]);

        $payload = [
            'type' => 'contabo_object_storage',
            'url' => $remoteUrl,
            'file_path' => null,
            'quality' => $quality !== '' ? $quality : 'auto',
            'format' => $format !== '' && $format !== 'auto' ? strtolower($format) : 'mp4',
            'file_size' => null,
            'duration_seconds' => $data['duration_seconds'] ?? $record?->duration_seconds,
            'is_primary' => (bool) ($data['is_primary'] ?? $record?->is_primary ?? false),
            'is_active' => false,
            'storage_target_key' => $service->targetKey(),
            'metadata' => $metadata,
        ];

        if ($record) {
            $record->update($payload);
            $videoSource = $record->fresh();
        } else {
            $videoSource = $owner->videoSources()->create($payload);
        }

        FetchVideoFromUrlJob::dispatch(
            $videoSource->id,
            $remoteUrl,
            $owner::class,
            (int) $owner->id,
            $quality,
            $format,
            'contabo_object_storage',
            $service->targetKey()
        )->onQueue('contabo-imports');

        return $videoSource;
    }

    private function normalizeContaboUploadState(mixed $state): string
    {
        if (is_array($state)) {
            $state = reset($state) ?: '';
        }

        return trim((string) $state);
    }

    private function isRemoteVideoPath(string $path): bool
    {
        return str_starts_with($path, 'http://') || str_starts_with($path, 'https://');
    }

    private function contaboObjectExists(string $path, ContaboObjectStorageService $service): bool
    {
        try {
            return Storage::disk($service->diskName())->exists($service->normalizeKey($path));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The generic public alias now points to object storage. When an admin
     * selects a different per-source target, stream object-to-object instead
     * of attempting Storage::path() or staging a large video locally.
     *
     * @return array{ok: bool, key?: string, public_url?: string, file_size?: int|null, inspection?: array<string, mixed>, error?: string|null}
     */
    private function copyPublicUploadToObjectStorage(string $uploadPath, ContaboObjectStorageService $service, object $owner, string $assetType, array $data): array
    {
        $source = Storage::disk('public');
        $destination = Storage::disk($service->diskName());
        $objectKey = $service->buildObjectKey(
            basename($uploadPath),
            $assetType,
            $owner::class,
            (int) $owner->id,
            (string) ($data['quality'] ?? 'auto'),
            (string) ($data['format'] ?? 'auto'),
        );
        $stream = $source->readStream($uploadPath);
        if (! is_resource($stream)) {
            return ['ok' => false, 'error' => 'The uploaded object could not be opened for transfer.'];
        }

        try {
            $written = $destination->writeStream($objectKey, $stream, ['visibility' => 'public']);
        } finally {
            fclose($stream);
        }
        if ($written !== true) {
            return ['ok' => false, 'error' => 'The selected object-storage target did not confirm the upload.'];
        }

        $publicUrl = $service->publicUrl($objectKey);
        $validation = $service->validateExistingObject($publicUrl);
        if (! ($validation['ok'] ?? false)) {
            return ['ok' => false, 'error' => (string) ($validation['error'] ?? 'The copied object failed validation.')];
        }

        $source->delete($uploadPath);

        return $validation;
    }

    private function registerContaboSourceWithNbx(VideoSource $source): void
    {
        app(MediaSourceSelectionService::class)->hydrateIdentity($source);

        if (! (bool) config('services.nbx_engine.enabled', false) || ! $source->storage_object_key) {
            return;
        }

        try {
            app(NbxVideoSourceService::class)->registerDirectStorageSource($source->fresh());
        } catch (\Throwable $exception) {
            $metadata = array_merge((array) ($source->metadata ?? []), [
                'nbx_storage_registration_error' => $exception->getMessage(),
                'nbx_storage_registration_failed_at' => now()->toIso8601String(),
            ]);
            VideoSource::withoutEvents(fn () => $source->forceFill(['metadata' => $metadata])->save());
            Log::warning('Direct object-storage source registration with NBX failed', [
                'video_source_id' => $source->id,
                'object_key' => $source->storage_object_key,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function objectStorageServiceForSource(VideoSource $record): ContaboObjectStorageService
    {
        $metadata = (array) ($record->metadata ?? []);
        $targetKey = $record->storage_target_key
            ?: ($metadata['storage_target_key'] ?? $metadata['nbx']['storage_target'] ?? null)
            ?: app(\App\Services\Storage\StorageTargetRegistry::class)->legacyKey();

        return app(ContaboObjectStorageService::class)->forTarget((string) $targetKey);
    }

    private function objectStorageUrlForSource(VideoSource $record): string
    {
        $metadata = is_array($record->metadata) ? $record->metadata : [];

        return (string) ($record->url ?: $record->file_path ?: ($metadata['public_url'] ?? ''));
    }

    private function sourceUsesKnownObjectStorageUrl(VideoSource $record): bool
    {
        $url = $this->objectStorageUrlForSource($record);

        return $url !== '' && $this->objectStorageServiceForSource($record)->isContaboPublicUrl($url);
    }

    /**
     * @return array{key: ?string, url: string, disk: string, size: int|null}
     */
    private function objectStorageBackfillPayload(VideoSource $record): array
    {
        $service = $this->objectStorageServiceForSource($record);
        $url = $this->objectStorageUrlForSource($record);
        $validation = $service->validateExistingObject($url);
        if (! ($validation['ok'] ?? false)) {
            throw new \RuntimeException(
                (string) ($validation['error'] ?? 'The object-storage source failed media validation and cannot be backfilled.')
            );
        }

        return [
            'key' => $validation['key'] ?? $service->objectKeyFromPublicUrl($url),
            'url' => $url,
            'disk' => $service->diskName(),
            'size' => $validation['file_size'] ?? $record->file_size,
        ];
    }
}
