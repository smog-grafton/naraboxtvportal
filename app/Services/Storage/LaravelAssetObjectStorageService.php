<?php

namespace App\Services\Storage;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Makes Laravel's normal public/private upload aliases resolve to an actual
 * configured object-storage target. This keeps existing controllers and
 * Filament FileUpload fields off the server filesystem without making them
 * know a provider-specific disk name.
 */
class LaravelAssetObjectStorageService
{
    public function __construct(private readonly StorageTargetRegistry $targets) {}

    public function configureApplicationDisks(): void
    {
        $this->configureDisk('public', $this->targetFor('public'), 'public');
        $this->configureDisk('private', $this->targetFor('private'), 'private');

        // Same-origin temporary staging avoids direct browser-to-S3 CORS and
        // presigned-upload failures. Final public/private uploads use targets.
        config(['livewire.temporary_file_upload.disk' => 'local']);
    }

    public function targetFor(string $visibility): StorageTarget
    {
        $configuredKey = (string) config(
            $visibility === 'private'
                ? 'storage_migration.default_private_target_key'
                : 'storage_migration.default_public_target_key',
            ''
        );

        if ($configuredKey !== '' && ! $this->targets->isAutoKey($configuredKey)) {
            $target = $this->targets->findOrFail($this->targets->normalizeStoredKey($configuredKey));
            if (! $target->enabled || ! $target->writable) {
                throw new RuntimeException("Configured {$visibility} asset target [{$target->label}] is not writable.");
            }

            return $target;
        }

        $target = collect($this->targets->enabled())
            ->filter(fn (StorageTarget $candidate): bool => $candidate->writable)
            ->sortByDesc(fn (StorageTarget $candidate): int => $candidate->priority)
            ->first();
        if (! $target instanceof StorageTarget) {
            throw new RuntimeException("No enabled writable object-storage target is available for {$visibility} Laravel assets.");
        }

        return $target;
    }

    private function configureDisk(string $alias, StorageTarget $target, string $visibility): void
    {
        $targetDisk = (array) config('filesystems.disks.'.$target->disk, []);
        if (($targetDisk['driver'] ?? null) !== 's3') {
            throw new RuntimeException("Storage target [{$target->label}] does not resolve to an S3-compatible disk.");
        }

        config([
            'filesystems.disks.'.$alias => array_merge($targetDisk, [
                'visibility' => $visibility,
                // Keep an alias distinct from the target disk even when both
                // happen to point at the same bucket. Existing code can keep
                // using "public" / "private" while targets stay dynamic.
                'throw' => true,
                'report' => true,
            ]),
        ]);
        Storage::forgetDisk($alias);
    }
}
