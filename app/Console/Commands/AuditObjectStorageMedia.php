<?php

namespace App\Console\Commands;

use App\Jobs\FetchVideoFromUrlJob;
use App\Models\Movie;
use App\Models\VideoSource;
use App\Services\ContaboObjectStorageService;
use App\Services\Storage\StorageTargetRegistry;
use Illuminate\Console\Command;

class AuditObjectStorageMedia extends Command
{
    protected $signature = 'media:audit-object-sources
        {--source=* : Audit one or more VideoSource IDs}
        {--movie=* : Audit object-storage sources belonging to one or more Movie IDs}
        {--all : Audit object-storage sources across the catalog}
        {--limit=250 : Maximum sources to inspect}
        {--repair : Re-fetch invalid objects when a retained original source URL is available}
        {--quarantine : Deactivate invalid objects even when they cannot be re-fetched}';

    protected $description = 'Audit stored media objects and selectively re-fetch truncated or invalid sources';

    public function handle(StorageTargetRegistry $targets): int
    {
        $sourceIds = $this->numericOptions('source');
        $movieIds = $this->numericOptions('movie');
        $auditAll = (bool) $this->option('all');

        if (! $auditAll && $sourceIds === [] && $movieIds === []) {
            $this->error('Choose --source=ID, --movie=ID, or explicitly pass --all.');

            return self::INVALID;
        }

        $limit = max(1, min(5000, (int) $this->option('limit')));
        $query = VideoSource::query()
            ->whereIn('type', ['contabo_object_storage', 'tele_ob', 'nbx-engine'])
            ->orderBy('id');

        if (! $auditAll) {
            $query->where(function ($nested) use ($sourceIds, $movieIds): void {
                if ($sourceIds !== []) {
                    $nested->whereIn('id', $sourceIds);
                }
                if ($movieIds !== []) {
                    $method = $sourceIds === [] ? 'where' : 'orWhere';
                    $nested->{$method}(function ($movies) use ($movieIds): void {
                        $movies->where('sourceable_type', Movie::class)
                            ->whereIn('sourceable_id', $movieIds);
                    });
                }
            });
        }

        $sources = $query->limit($limit)->get();
        if ($sources->isEmpty()) {
            $this->warn('No matching object-storage video sources were found.');

            return self::SUCCESS;
        }

        $repair = (bool) $this->option('repair');
        $quarantine = (bool) $this->option('quarantine');
        $rows = [];
        $invalid = 0;
        $queued = 0;

        foreach ($sources as $source) {
            $metadata = (array) ($source->metadata ?? []);
            $targetKey = (string) (
                $source->storage_target_key
                ?: ($metadata['storage_target_key'] ?? data_get($metadata, 'nbx.storage_target'))
                ?: $targets->legacyKey()
            );

            try {
                $storage = app(ContaboObjectStorageService::class)->forTarget($targetKey);
                $objectUrl = $this->objectUrl($source, $storage);
                if ($objectUrl === null) {
                    throw new \RuntimeException('No URL belonging to the configured storage target was found.');
                }

                $result = $storage->validateExistingObject($objectUrl);
                if (! ($result['ok'] ?? false)) {
                    throw new \RuntimeException((string) ($result['error'] ?? 'Object validation failed.'));
                }

                $rows[] = [
                    $source->id,
                    $targetKey,
                    'valid',
                    isset($result['file_size']) ? number_format((int) $result['file_size']) : 'unknown',
                    'unchanged',
                ];
            } catch (\Throwable $error) {
                $invalid++;
                $originalUrl = $this->retainedOriginalUrl($source, $storage ?? null, $objectUrl ?? null);
                $action = 'reported';

                if ($repair && $originalUrl !== null) {
                    $this->markInvalid($source, $error->getMessage(), true, $originalUrl);
                    FetchVideoFromUrlJob::dispatch(
                        $source->id,
                        $originalUrl,
                        $source->sourceable_type,
                        (int) $source->sourceable_id,
                        (string) ($source->quality ?: 'auto'),
                        (string) ($source->format ?: 'auto'),
                        'contabo_object_storage',
                        $targetKey,
                    )->onQueue('contabo-imports');
                    $queued++;
                    $action = 'repair queued';
                } elseif ($quarantine) {
                    $this->markInvalid($source, $error->getMessage(), false, $originalUrl);
                    $action = $originalUrl === null ? 'quarantined; original URL missing' : 'quarantined';
                } elseif ($repair) {
                    $action = 'not changed; original URL missing';
                }

                $rows[] = [
                    $source->id,
                    $targetKey,
                    'invalid: '.mb_substr($error->getMessage(), 0, 120),
                    '—',
                    $action,
                ];
            }
        }

        $this->table(['Source', 'Target', 'Result', 'Stored bytes', 'Action'], $rows);
        $this->line(sprintf(
            'Audited %d source(s): %d valid, %d invalid, %d repair job(s) queued.',
            $sources->count(),
            $sources->count() - $invalid,
            $invalid,
            $queued,
        ));

        return $invalid > 0 && ! $repair && ! $quarantine ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<int> */
    private function numericOptions(string $name): array
    {
        return array_values(array_unique(array_map(
            'intval',
            array_filter((array) $this->option($name), static fn ($value): bool => ctype_digit((string) $value) && (int) $value > 0),
        )));
    }

    private function objectUrl(VideoSource $source, ContaboObjectStorageService $storage): ?string
    {
        $metadata = (array) ($source->metadata ?? []);
        foreach ([
            $metadata['public_url'] ?? null,
            $metadata['download_url'] ?? null,
            $metadata['mp4_url'] ?? null,
            $source->file_path,
            $source->url,
        ] as $candidate) {
            $candidate = is_string($candidate) ? trim($candidate) : '';
            if ($candidate !== '' && $storage->isContaboPublicUrl($candidate)) {
                return $candidate;
            }
        }

        if (is_string($source->storage_object_key) && trim($source->storage_object_key) !== '') {
            return $storage->publicUrl($source->storage_object_key);
        }

        return null;
    }

    private function retainedOriginalUrl(
        VideoSource $source,
        ?ContaboObjectStorageService $storage,
        ?string $objectUrl,
    ): ?string {
        $metadata = (array) ($source->metadata ?? []);
        foreach ([
            $metadata['source_url'] ?? null,
            $metadata['original_url'] ?? null,
            data_get($metadata, 'processing_config.input.source_url'),
            data_get($metadata, 'nbx.source_url'),
        ] as $candidate) {
            $candidate = is_string($candidate) ? trim($candidate) : '';
            if ($candidate === '' || $candidate === $objectUrl || filter_var($candidate, FILTER_VALIDATE_URL) === false) {
                continue;
            }
            if (! in_array(strtolower((string) parse_url($candidate, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                continue;
            }
            if ($storage !== null && $storage->isContaboPublicUrl($candidate)) {
                continue;
            }

            return $candidate;
        }

        return null;
    }

    private function markInvalid(VideoSource $source, string $error, bool $queued, ?string $originalUrl): void
    {
        $metadata = (array) ($source->metadata ?? []);
        $metadata['media_validation_status'] = 'failed';
        $metadata['media_validation_error'] = mb_substr($error, 0, 1000);
        $metadata['media_validation_failed_at'] = now()->toIso8601String();
        $metadata['fetch_status'] = $queued ? 'queued' : 'failed';
        $metadata['repair'] = array_filter([
            'status' => $queued ? 'queued' : 'needs_original',
            'source_url' => $originalUrl,
            'queued_at' => $queued ? now()->toIso8601String() : null,
        ], static fn ($value): bool => $value !== null);

        $source->update([
            'is_active' => false,
            'health_status' => 'invalid',
            'last_health_check_at' => now(),
            'last_health_error' => mb_substr($error, 0, 1000),
            'consecutive_failures' => max(1, (int) $source->consecutive_failures + 1),
            'verified_at' => null,
            'metadata' => $metadata,
        ]);
    }
}
