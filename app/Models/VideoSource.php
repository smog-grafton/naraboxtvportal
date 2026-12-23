<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class VideoSource extends Model
{
    protected $fillable = [
        'sourceable_type',
        'sourceable_id',
        'type',
        'url',
        'file_path',
        'quality',
        'format',
        'media_role',
        'server_key',
        'source_group',
        'quality_label',
        'file_size',
        'duration_seconds',
        'is_primary',
        'is_active',
        'health_status',
        'last_health_check_at',
        'last_http_status',
        'last_health_error',
        'consecutive_failures',
        'verified_at',
        'storage_disk',
        'storage_bucket',
        'storage_object_key',
        'storage_target_key',
        'nbx_asset_id',
        'processing_job_id',
        'deleted_from_storage_at',
        'primary_changed_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'duration_seconds' => 'integer',
            'is_primary' => 'boolean',
            'is_active' => 'boolean',
            'last_health_check_at' => 'datetime',
            'last_http_status' => 'integer',
            'consecutive_failures' => 'integer',
            'verified_at' => 'datetime',
            'deleted_from_storage_at' => 'datetime',
            'primary_changed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function activationRequested(): bool
    {
        return (bool) ($this->metadata['parent_requested_active'] ?? true)
            && (bool) ($this->metadata['requested_active'] ?? true)
            && (bool) ($this->metadata['desired_is_active'] ?? true);
    }

    protected static function boot()
    {
        parent::boot();

        // Automatically sync to download sources when video source is created or updated
        static::created(function ($videoSource) {
            $videoSource->syncToDownloadSource();
            app(\App\Services\VideoSourceDerivationService::class)->ensureDerivedSourcesForCdnUrl($videoSource);
        });

        static::updated(function ($videoSource) {
            $videoSource->forgetReplacedDownloadSource();
            $videoSource->syncToDownloadSource();
            app(\App\Services\VideoSourceDerivationService::class)->ensureDerivedSourcesForCdnUrl($videoSource);
        });

        static::saved(function (VideoSource $source): void {
            if ($source->wasRecentlyCreated || $source->wasChanged([
                'is_active', 'health_status', 'verified_at', 'url', 'file_path', 'metadata',
            ])) {
                app(\App\Services\ContentAutoActivationService::class)->sourceChanged($source);
            }
        });

        // Delete corresponding download source when video source is deleted
        static::deleted(function ($videoSource) {
            $videoSource->deleteDownloadSource();
        });
    }

    /**
     * Sync this video source to a download source
     * Only syncs downloadable source types (not youtube/vimeo)
     */
    public function syncToDownloadSource()
    {
        // Only sync downloadable types
        if (! $this->isDownloadableSourceType()) {
            return;
        }

        // Only sync if active
        if (! $this->is_active) {
            // If video source is inactive, deactivate corresponding download source
            $this->deleteDownloadSource();

            return;
        }

        // Map sourceable to downloadable (same structure)
        $downloadableType = $this->sourceable_type;
        $downloadableId = $this->sourceable_id;

        $downloadUrl = $this->downloadableUrl();

        // Check if download source already exists for this video source
        // Use a unique identifier based on video source ID
        $existingDownloadQuery = DownloadSource::where('downloadable_type', $downloadableType)
            ->where('downloadable_id', $downloadableId)
            ->where('type', $this->type);

        if ($this->type === 'bunny_stream') {
            $existingDownloadSource = $existingDownloadQuery->first();
        } else {
            $existingDownloadSource = $existingDownloadQuery->where(function ($query) use ($downloadUrl) {
                // Match by URL for url/fetched types, or file_path for local/fetched
                if ($this->usesDownloadUrlColumn() && $downloadUrl) {
                    $query->where('url', $downloadUrl);
                } elseif (in_array($this->type, ['fetched', 'local']) && $this->file_path) {
                    $query->where('file_path', $this->file_path);
                } else {
                    // Fallback: match by quality and format
                    $query->where('quality', $this->quality ?? 'auto')
                        ->where('format', $this->format ?? 'mp4');
                }
            })
                ->first();
        }

        // Determine quality and format
        $quality = $this->quality;
        if (empty($quality) || $quality === 'auto') {
            // Try to infer quality from file_path or URL if available
            $quality = 'auto';
        }

        $format = $this->format;
        if (empty($format) || $format === 'auto') {
            // Try to extract format from file_path or URL
            if ($this->file_path) {
                $pathInfo = pathinfo($this->file_path);
                $format = $pathInfo['extension'] ?? 'mp4';
            } elseif ($this->url) {
                $parsedUrl = parse_url($this->url);
                $path = $parsedUrl['path'] ?? '';
                if (preg_match('/\.([a-z0-9]+)$/i', $path, $matches)) {
                    $format = strtolower($matches[1]);
                } else {
                    $format = 'mp4';
                }
            } else {
                $format = 'mp4';
            }
        }

        $downloadFormat = $this->downloadableFormat($downloadUrl, $format);

        if (! $downloadUrl || $this->isHlsDownloadCandidate($downloadUrl, $downloadFormat)) {
            $this->deleteDownloadSource();

            return;
        }

        $downloadData = [
            'downloadable_type' => $downloadableType,
            'downloadable_id' => $downloadableId,
            'type' => $this->type,
            'url' => $this->usesDownloadUrlColumn() || ! $this->file_path ? $downloadUrl : null,
            'file_path' => in_array($this->type, ['fetched', 'local'], true) && $this->file_path ? $this->file_path : null,
            'quality' => $quality,
            'format' => $downloadFormat,
            'file_size' => $this->file_size,
            'label' => $quality.' '.strtoupper($downloadFormat),
            'is_active' => $this->is_active,
            'storage_target_key' => $this->storage_target_key,
        ];

        if ($existingDownloadSource) {
            // Update existing download source
            $existingDownloadSource->update($downloadData);
        } else {
            // Create new download source
            DownloadSource::create($downloadData);
        }
    }

    /**
     * Delete the download link that belongs to this video source.
     *
     * A source with no URL/file identity (for example a Telescope import that
     * is still pending) owns no link, so nothing is deleted; previously the
     * empty filter removed every link of that type for the title. A link is
     * also kept while another active source of the same title still serves it.
     */
    public function deleteDownloadSource()
    {
        $identity = $this->downloadIdentity();
        if ($identity === null) {
            return;
        }

        if (! isset($identity['bunny_stream']) && $this->siblingServesDownloadIdentity($identity)) {
            return;
        }

        DownloadSource::where('downloadable_type', $this->sourceable_type)
            ->where('downloadable_id', $this->sourceable_id)
            ->where('type', $this->type)
            ->when(isset($identity['url']), fn ($query) => $query->where('url', $identity['url']))
            ->when(isset($identity['file_path']), fn ($query) => $query->where('file_path', $identity['file_path']))
            ->delete();
    }

    /**
     * When a source is replaced (new URL, file or type), remove the download
     * link of the previous media so downloads never serve a stale file.
     */
    public function forgetReplacedDownloadSource(): void
    {
        if (! $this->wasChanged(['type', 'url', 'file_path', 'metadata', 'sourceable_type', 'sourceable_id'])) {
            return;
        }

        $previous = $this->newFromBuilder($this->getRawOriginal());
        $previousIdentity = $previous->downloadIdentity();
        if ($previousIdentity === null) {
            return;
        }

        $sameLink = $previousIdentity === $this->downloadIdentity()
            && $previous->type === $this->type
            && $previous->sourceable_type === $this->sourceable_type
            && (string) $previous->sourceable_id === (string) $this->sourceable_id;
        if (! $sameLink) {
            $previous->deleteDownloadSource();
        }
    }

    /** @return array{url?: string, file_path?: string, bunny_stream?: true}|null */
    private function downloadIdentity(): ?array
    {
        if (! $this->isDownloadableSourceType()) {
            return null;
        }
        if ($this->type === 'bunny_stream') {
            return ['bunny_stream' => true];
        }
        if ($this->usesDownloadUrlColumn() && ($url = $this->downloadableUrl())) {
            return ['url' => $url];
        }
        if (in_array($this->type, ['fetched', 'local'], true) && $this->file_path) {
            return ['file_path' => (string) $this->file_path];
        }

        return null;
    }

    /** @param  array<string, string|true>  $identity */
    private function siblingServesDownloadIdentity(array $identity): bool
    {
        return static::query()
            ->where('sourceable_type', $this->sourceable_type)
            ->where('sourceable_id', $this->sourceable_id)
            ->where('type', $this->type)
            ->where('is_active', true)
            ->when($this->exists, fn ($query) => $query->whereKeyNot($this->getKey()))
            ->get()
            ->contains(fn (VideoSource $sibling): bool => $sibling->downloadIdentity() === $identity);
    }

    public function sourceable(): MorphTo
    {
        return $this->morphTo();
    }

    public function getFullUrlAttribute(): ?string
    {
        if ($url = $this->metadataBackedUrl(includeHls: true)) {
            return $url;
        }

        if (in_array($this->type, ['contabo_object_storage', 'tele_ob', 'telescope', 'telescope_remote_url'], true)) {
            return $this->downloadableUrl();
        }

        if ($this->type === 'local' || $this->type === 'fetched') {
            $path = $this->file_path ?: $this->url;
            if (! $path) {
                return $this->url ?: null;
            }

            if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                return $path;
            }

            return asset('storage/'.ltrim($path, '/'));
        }

        return $this->url ?: $this->file_path;
    }

    private function downloadableUrl(): ?string
    {
        if ($url = $this->metadataBackedUrl(includeHls: false)) {
            return $url;
        }

        if (in_array($this->type, ['contabo_object_storage', 'tele_ob', 'telescope', 'telescope_remote_url'], true)) {
            $metadata = is_array($this->metadata) ? $this->metadata : [];

            foreach ([
                $metadata['public_url'] ?? null,
                $metadata['download_url'] ?? null,
                $metadata['mp4_url'] ?? null,
                $this->url,
                $this->file_path,
            ] as $url) {
                if (is_string($url) && trim($url) !== '') {
                    return trim($url);
                }
            }

            return null;
        }

        if ($this->type !== 'bunny_stream') {
            return $this->url ?: $this->file_path;
        }

        $metadata = is_array($this->metadata) ? $this->metadata : [];
        $playback = is_array($metadata['bunny_stream_playback'] ?? null) ? $metadata['bunny_stream_playback'] : [];

        foreach ([
            $playback['download_url'] ?? null,
            $metadata['download_url'] ?? null,
            $playback['original_url'] ?? null,
            $metadata['original_url'] ?? null,
            $playback['mp4_url'] ?? null,
            $metadata['mp4_url'] ?? null,
            $playback['mp4_play_url'] ?? null,
            $metadata['mp4_play_url'] ?? null,
            $metadata['source_url'] ?? null,
        ] as $url) {
            if (is_string($url) && trim($url) !== '') {
                return trim($url);
            }
        }

        return null;
    }

    private function metadataBackedUrl(bool $includeHls): ?string
    {
        $metadata = is_array($this->metadata) ? $this->metadata : [];

        $candidates = [
            $metadata['mp4_play_url'] ?? null,
            $metadata['mp4_url'] ?? null,
            $metadata['download_mp4_url'] ?? null,
            $metadata['download_url'] ?? null,
            $metadata['original_url'] ?? null,
            $metadata['public_url'] ?? null,
            $metadata['source_url'] ?? null,
        ];

        if ($includeHls) {
            $candidates[] = $metadata['hls_master_url'] ?? null;
            $candidates[] = $metadata['hls_url'] ?? null;
        }

        foreach ($candidates as $url) {
            if (! is_string($url) || trim($url) === '') {
                continue;
            }

            $url = trim($url);
            if (! $includeHls && $this->isHlsDownloadCandidate($url, null)) {
                continue;
            }

            return $url;
        }

        return null;
    }

    private function isDownloadableSourceType(): bool
    {
        return in_array($this->type, [
            'url',
            'direct',
            'upload',
            'uploaded',
            'local',
            'fetched',
            'curl',
            'cdn',
            'legacy_cdn',
            'contabo',
            'contabo_object_storage',
            'tele_ob',
            'telescope',
            'telescope_remote_url',
            'bunny_stream',
            'nbx-engine',
        ], true);
    }

    private function usesDownloadUrlColumn(): bool
    {
        return in_array($this->type, [
            'url',
            'direct',
            'upload',
            'uploaded',
            'cdn',
            'legacy_cdn',
            'contabo',
            'contabo_object_storage',
            'tele_ob',
            'telescope',
            'telescope_remote_url',
            'bunny_stream',
            'nbx-engine',
        ], true);
    }

    private function downloadableFormat(?string $downloadUrl, ?string $fallback): string
    {
        if (in_array($this->type, ['bunny_stream', 'nbx-engine'], true)) {
            return 'mp4';
        }

        if ($fallback && $fallback !== 'auto') {
            return $fallback;
        }

        $path = is_string($downloadUrl) ? parse_url($downloadUrl, PHP_URL_PATH) : null;
        $extension = is_string($path) ? pathinfo($path, PATHINFO_EXTENSION) : '';

        return $extension !== '' ? strtolower($extension) : 'mp4';
    }

    private function isHlsDownloadCandidate(?string $url, ?string $format): bool
    {
        if (strtolower((string) $format) === 'm3u8') {
            return true;
        }

        $path = is_string($url) ? strtolower((string) parse_url($url, PHP_URL_PATH)) : '';

        return str_ends_with($path, '.m3u8');
    }
}
