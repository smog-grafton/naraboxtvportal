<?php

namespace App\Services\Storage;

use App\Jobs\MigrateLaravelAsset;
use App\Models\StorageMigrationItem;
use App\Models\StorageMigrationRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use SplFileInfo;

/**
 * Durable migration of Laravel-owned assets only. NBX/Teletyde video files
 * are represented as skipped inventory records and are never queued here.
 */
class LaravelAssetMigrationService
{
    public function __construct(private readonly StorageTargetRegistry $targets) {}

    /**
     * @param  array<int, string>  $onlyCategories
     * @return array<int, array<string, mixed>>
     */
    public function discover(array $onlyCategories = []): array
    {
        $sourceDisk = (string) config('storage_migration.source_disk', 'public');
        $root = realpath(Storage::disk($sourceDisk)->path(''));
        if ($root === false || ! is_dir($root)) {
            throw new RuntimeException("Storage migration source disk [{$sourceDisk}] is not a local readable directory.");
        }

        $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->isLink()) {
                continue;
            }

            $realPath = realpath($file->getPathname());
            if ($realPath === false || ! str_starts_with($realPath, $rootPrefix)) {
                continue;
            }

            $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($realPath, strlen($rootPrefix)));
            [$category, $visibility, $eligible, $skipReason] = $this->classify($path);
            if ($onlyCategories !== [] && ! in_array($category, $onlyCategories, true)) {
                continue;
            }

            $files[] = [
                'source_disk' => $sourceDisk,
                'source_path' => $path,
                'category' => $category,
                'visibility' => $visibility,
                'eligible' => $eligible,
                'skip_reason' => $skipReason,
                'file_size' => max(0, (int) $file->getSize()),
            ];
        }

        usort($files, fn (array $left, array $right): int => $left['source_path'] <=> $right['source_path']);

        return $files;
    }

    /**
     * Scan files into durable tracking records. A dry run records the audit,
     * but cannot be queued or delete local source files.
     *
     * @param  array<int, string>  $categories
     */
    public function scan(
        ?int $actorId = null,
        array $categories = [],
        bool $dryRun = false,
        bool $verify = true,
        bool $deleteLocalSource = false,
        ?string $publicTargetKey = null,
        ?string $privateTargetKey = null,
    ): StorageMigrationRun {
        $sourceDisk = (string) config('storage_migration.source_disk', 'public');
        $assets = $this->discover($categories);
        $hasPublicAssets = collect($assets)->contains(fn (array $asset): bool => $asset['eligible'] && $asset['visibility'] === 'public');
        $hasPrivateAssets = collect($assets)->contains(fn (array $asset): bool => $asset['eligible'] && $asset['visibility'] === 'private');
        $publicTarget = $hasPublicAssets ? $this->migrationTarget($publicTargetKey ?? config('storage_migration.default_public_target_key')) : null;
        $privateTarget = $hasPrivateAssets ? $this->migrationTarget($privateTargetKey ?? config('storage_migration.default_private_target_key')) : null;

        $run = StorageMigrationRun::query()->create([
            'source_disk' => $sourceDisk,
            'public_destination_target_key' => $publicTarget?->key,
            'private_destination_target_key' => $privateTarget?->key,
            // The original tracking table deliberately has non-null disk
            // columns. A public-only/private-only scan has no destination of
            // the other visibility, so retain an empty unused value rather
            // than inventing a generic disk or requiring an irrelevant one.
            'public_destination_disk' => $publicTarget?->disk ?? '',
            'private_destination_disk' => $privateTarget?->disk ?? '',
            'status' => $dryRun ? 'dry_run' : 'scanned',
            'options' => [
                'categories' => array_values($categories),
                'dry_run' => $dryRun,
                'verify_after_upload' => $verify,
                'delete_local_source' => $dryRun ? false : $deleteLocalSource,
            ],
            'created_by' => $actorId,
        ]);

        foreach ($assets as $asset) {
            // NBX/Teletyde video inventory remains visible as skipped audit
            // evidence, but it is not assigned a Laravel migration target.
            $destinationTarget = ! $asset['eligible']
                ? null
                : ($asset['visibility'] === 'private' ? $privateTarget : $publicTarget);
            $existing = StorageMigrationItem::query()
                ->where('source_disk', $asset['source_disk'])
                ->where('source_path', $asset['source_path'])
                ->first();
            $unchangedAndVerified = $existing
                && $existing->status === StorageMigrationItem::VERIFIED
                && (int) $existing->file_size === (int) $asset['file_size'];

            // A second inventory scan must not reset work already queued or
            // owned by a worker, or move it into a different migration run.
            if ($existing && in_array($existing->status, [StorageMigrationItem::QUEUED, StorageMigrationItem::MIGRATING], true)) {
                continue;
            }

            StorageMigrationItem::query()->updateOrCreate(
                ['source_disk' => $asset['source_disk'], 'source_path' => $asset['source_path']],
                [
                    'storage_migration_run_id' => $run->id,
                    'destination_target_key' => $destinationTarget?->key,
                    'destination_disk' => $destinationTarget?->disk,
                    'category' => $asset['category'],
                    'visibility' => $asset['visibility'],
                    'destination_path' => $asset['source_path'],
                    'file_size' => $asset['file_size'],
                    'status' => ! $asset['eligible'] ? StorageMigrationItem::SKIPPED : ($unchangedAndVerified ? StorageMigrationItem::VERIFIED : StorageMigrationItem::PENDING),
                    'verification_status' => ! $asset['eligible'] ? 'not_applicable' : ($unchangedAndVerified ? 'verified' : 'pending'),
                    'last_error' => $asset['skip_reason'],
                    'migrated_at' => $unchangedAndVerified ? $existing->migrated_at : null,
                    'verified_at' => $unchangedAndVerified ? $existing->verified_at : null,
                ],
            );
        }

        return $this->refreshRun($run);
    }

    public function queue(StorageMigrationRun $run): StorageMigrationRun
    {
        if (! config('storage_migration.queue_enabled')) {
            throw new RuntimeException('Asset migration is paused. Enable STORAGE_MIGRATION_QUEUE_ENABLED for a reviewed migration window.');
        }
        $items = $this->pendingMigrationItems($run);
        $this->assertRunCanMigrate($run, $items);

        $run->update(['status' => 'running', 'started_at' => $run->started_at ?? now(), 'completed_at' => null]);
        $items
            ->orderBy('id')
            ->limit(max(1, min(100, (int) config('storage_migration.batch_size', 20))))
            ->get()->each(fn (StorageMigrationItem $item) => $this->queueItem($item));

        return $run->fresh();
    }

    public function queueItem(StorageMigrationItem $item): bool
    {
        if (! config('storage_migration.queue_enabled')) {
            throw new RuntimeException('Asset migration is paused. Enable STORAGE_MIGRATION_QUEUE_ENABLED for a reviewed migration window.');
        }
        $this->assertRunCanMigrate($item->run, $item->run->items()->whereKey($item->id));

        return DB::transaction(function () use ($item): bool {
            $claimed = StorageMigrationItem::query()->whereKey($item->id)
                ->whereIn('status', [StorageMigrationItem::PENDING, StorageMigrationItem::FAILED])
                ->update(['status' => StorageMigrationItem::QUEUED, 'last_error' => null]);
            if ($claimed !== 1) {
                return false;
            }
            MigrateLaravelAsset::dispatch($item->id)->afterCommit();

            return true;
        });
    }

    /**
     * Move a deliberately small, reviewed Laravel-asset batch in the current
     * request. This is for an operator who needs a few files moved now; large
     * migrations still belong on resumable queue workers.
     */
    public function migrateNow(StorageMigrationRun $run, ?int $requestedFileCount = null): StorageMigrationRun
    {
        $maxFiles = max(1, (int) config('storage_migration.direct_max_files', 100));
        $requestedFileCount = max(1, min($requestedFileCount ?? $maxFiles, $maxFiles));
        $items = $this->pendingMigrationItems($run)->orderBy('id')->limit($requestedFileCount);
        $this->assertRunCanMigrate($run, $items);

        // MySQL applies LIMIT after aggregate functions. Calling count() or
        // sum() on this limited query would therefore count every pending item
        // in the run, not just the reviewed batch selected by the operator.
        // Materialize the intentionally tiny batch first, then calculate its
        // real count and total before opening any source streams.
        $selectedItems = $items->get();
        $fileCount = $selectedItems->count();
        $totalBytes = (int) $selectedItems->sum('file_size');
        if ($fileCount === 0) {
            throw new RuntimeException('This reviewed scan has no pending or failed files to move now.');
        }

        $maxBytes = max(1, (int) config('storage_migration.direct_max_bytes', 536_870_912));
        if ($totalBytes > $maxBytes) {
            throw new RuntimeException("The next {$fileCount} files total ".$this->formatBytes($totalBytes).' and exceed the immediate-move size limit of '.$this->formatBytes($maxBytes).'. Choose fewer files or use Queue migration.');
        }

        $run->update(['status' => 'running', 'started_at' => $run->started_at ?? now(), 'completed_at' => null]);
        $claimed = collect();
        $selectedItems->each(function (StorageMigrationItem $item) use ($claimed): void {
            if ($this->claim($item)) {
                $claimed->push($item->fresh());
            }
        });
        if ($claimed->isEmpty()) {
            throw new RuntimeException('The selected pending files are already being handled by a worker. Refresh the list and choose another batch.');
        }
        $claimed->each(fn (StorageMigrationItem $item) => $this->migrateClaimed($item));

        return $this->refreshRun($run->fresh());
    }

    public function migrateQueuedItem(int $itemId): ?StorageMigrationItem
    {
        $item = StorageMigrationItem::query()->find($itemId);

        return $item ? $this->migrate($item) : null;
    }

    public function migrate(StorageMigrationItem $item): StorageMigrationItem
    {
        if (in_array($item->status, [StorageMigrationItem::SKIPPED, StorageMigrationItem::VERIFIED], true)) {
            return $item;
        }

        if (! $this->claim($item)) {
            return $item->fresh();
        }

        return $this->migrateClaimed($item->fresh());
    }

    private function migrateClaimed(StorageMigrationItem $item): StorageMigrationItem
    {
        $source = Storage::disk($item->source_disk);

        try {
            $target = $this->targetForItem($item);
            $destination = $this->targets->disk($target);
            if (! $source->exists($item->source_path)) {
                throw new RuntimeException('The local source file no longer exists.');
            }
            if ($item->source_disk === $target->disk) {
                throw new RuntimeException('Source and destination disks must be different for a migration.');
            }

            $stream = $source->readStream($item->source_path);
            if (! is_resource($stream)) {
                throw new RuntimeException('Unable to open the local source file for reading.');
            }

            try {
                $written = $destination->writeStream((string) $item->destination_path, $stream, [
                    'visibility' => $item->visibility,
                ]);
            } finally {
                fclose($stream);
            }
            if ($written !== true) {
                throw new RuntimeException('Destination storage did not confirm the upload.');
            }

            $item->update(['status' => StorageMigrationItem::MIGRATED, 'migrated_at' => now(), 'verification_status' => 'pending']);
            $verify = (bool) ($item->run?->options['verify_after_upload'] ?? true);
            if ($verify) {
                $this->verify($item->fresh());
            }

            $item = $item->fresh();
            if (
                $item->status === StorageMigrationItem::VERIFIED
                && (bool) ($item->run?->options['delete_local_source'] ?? false)
            ) {
                $source->delete($item->source_path);
            }
        } catch (\Throwable $exception) {
            $item->update([
                'status' => StorageMigrationItem::FAILED,
                'verification_status' => 'failed',
                'last_error' => mb_substr($exception->getMessage(), 0, 60000),
            ]);
        }

        $item = $item->fresh();
        if ($item->run) {
            $this->refreshRun($item->run);
        }

        return $item;
    }

    public function verify(StorageMigrationItem $item): bool
    {
        try {
            $destination = $this->targets->disk($this->targetForItem($item));
            $exists = $destination->exists((string) $item->destination_path);
            $sizeMatches = $exists && (int) $destination->size((string) $item->destination_path) === (int) $item->file_size;
            if (! $sizeMatches) {
                throw new RuntimeException('Destination verification failed: object is missing or its size differs from the local source.');
            }

            $item->update([
                'status' => StorageMigrationItem::VERIFIED,
                'verification_status' => 'verified',
                'verified_at' => now(),
                'last_error' => null,
            ]);

            return true;
        } catch (\Throwable $exception) {
            $item->update([
                'status' => StorageMigrationItem::FAILED,
                'verification_status' => 'failed',
                'last_error' => mb_substr($exception->getMessage(), 0, 60000),
            ]);

            return false;
        }
    }

    /** @return array{ok: bool, message: string} */
    public function healthCheck(string $targetKey, bool $private = false): array
    {
        $path = '.narabox-health/'.bin2hex(random_bytes(12)).'.txt';
        $contents = 'NaraBox storage health check '.now()->toIso8601String();

        try {
            $target = $this->migrationTarget($targetKey);
            $this->assertTargetConfigured($target);
            $storage = $this->targets->disk($target);
            if ($storage->put($path, $contents, ['visibility' => $private ? 'private' : 'public']) !== true) {
                throw new RuntimeException('Storage provider did not confirm the test write.');
            }
            $readBack = $storage->get($path);
            $storage->delete($path);
            if ($readBack !== $contents) {
                throw new RuntimeException('Storage provider returned different test content.');
            }

            return ['ok' => true, 'message' => "{$target->label} ({$target->bucket}) accepted, read, and deleted a temporary test object."];
        } catch (\Throwable $exception) {
            return ['ok' => false, 'message' => "Object-storage health check failed: {$exception->getMessage()}"];
        }
    }

    private function migrationTarget(?string $key): StorageTarget
    {
        if ($this->targets->isAutoKey($key)) {
            throw new RuntimeException('Choose a specific enabled, writable object-storage target. Laravel asset migrations do not use the automatic video destination.');
        }

        $target = $this->targets->findOrFail($this->targets->normalizeStoredKey($key));
        if (! $target->enabled) {
            throw new RuntimeException("Storage target [{$target->label}] is disabled.");
        }
        if (! $target->writable) {
            throw new RuntimeException("Storage target [{$target->label}] is read-only.");
        }

        return $target;
    }

    private function targetForItem(StorageMigrationItem $item): StorageTarget
    {
        if (! $item->destination_target_key) {
            throw new RuntimeException('This migration item predates logical storage targets. Scan it again and select its actual object-storage target before uploading.');
        }

        return $this->migrationTarget($item->destination_target_key);
    }

    private function assertTargetConfigured(StorageTarget $target): void
    {
        $gateway = app(\App\Services\ContaboObjectStorageService::class)->forTarget($target->key);
        if (! $gateway->isConfigured()) {
            throw new RuntimeException($gateway->configurationError());
        }
    }

    private function pendingMigrationItems(StorageMigrationRun $run)
    {
        return $run->items()->whereIn('status', [StorageMigrationItem::PENDING, StorageMigrationItem::FAILED]);
    }

    private function claim(StorageMigrationItem $item): bool
    {
        return StorageMigrationItem::query()
            ->whereKey($item->id)
            ->whereIn('status', [StorageMigrationItem::PENDING, StorageMigrationItem::FAILED, StorageMigrationItem::QUEUED])
            ->update([
                'status' => StorageMigrationItem::MIGRATING,
                'attempts' => DB::raw('attempts + 1'),
                'last_error' => null,
            ]) === 1;
    }

    private function assertRunCanMigrate(StorageMigrationRun $run, $items): void
    {
        if ((bool) ($run->options['dry_run'] ?? false)) {
            throw new RuntimeException('A dry run is an audit only. Scan again without dry run before moving assets.');
        }
        if ((clone $items)->whereNull('destination_target_key')->exists()) {
            throw new RuntimeException('This run has no selected object-storage target. Run a new scan and choose an enabled Contabo, R2, or managed target.');
        }
        if ((clone $items)->where('destination_disk', $run->source_disk)->exists()) {
            throw new RuntimeException('Source and destination disks overlap. Choose an object-storage target, then run a new scan.');
        }
        (clone $items)->pluck('destination_target_key')->filter()->unique()->each(function (string $key): void {
            $this->assertTargetConfigured($this->migrationTarget($key));
        });
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }

        return number_format($bytes / 1024 / 1024, 1).' MB';
    }

    public function refreshRun(StorageMigrationRun $run): StorageMigrationRun
    {
        $items = $run->items();
        $totalFiles = (clone $items)->count();
        $eligibleFiles = (clone $items)->where('status', '!=', StorageMigrationItem::SKIPPED)->count();
        $verifiedFiles = (clone $items)->where('status', StorageMigrationItem::VERIFIED)->count();
        $migratedFiles = (clone $items)->where('status', StorageMigrationItem::MIGRATED)->count();
        $failedFiles = (clone $items)->where('status', StorageMigrationItem::FAILED)->count();
        $skippedFiles = (clone $items)->where('status', StorageMigrationItem::SKIPPED)->count();
        $pendingFiles = (clone $items)->whereIn('status', [StorageMigrationItem::PENDING, StorageMigrationItem::QUEUED, StorageMigrationItem::MIGRATING])->count();
        $totalBytes = (int) ((clone $items)->sum('file_size'));
        $transferredBytes = (int) ((clone $items)->whereIn('status', [StorageMigrationItem::MIGRATED, StorageMigrationItem::VERIFIED])->sum('file_size'));
        $status = $run->status;
        if ($status === 'running' && $pendingFiles === 0) {
            $status = $failedFiles > 0 ? 'completed_with_failures' : 'completed';
        }

        $run->update([
            'status' => $status,
            'total_files' => $totalFiles,
            'eligible_files' => $eligibleFiles,
            'processed_files' => $verifiedFiles + $migratedFiles + $failedFiles + $skippedFiles,
            'successful_files' => $verifiedFiles,
            'failed_files' => $failedFiles,
            'skipped_files' => $skippedFiles,
            'total_bytes' => $totalBytes,
            'transferred_bytes' => $transferredBytes,
            'completed_at' => in_array($status, ['completed', 'completed_with_failures'], true) ? now() : null,
        ]);

        return $run->fresh();
    }

    /** @return array{0: string, 1: string, 2: bool, 3: ?string} */
    private function classify(string $path): array
    {
        $normalized = ltrim(str_replace('\\', '/', $path), '/');
        $filename = basename($normalized);
        if (in_array($filename, (array) config('storage_migration.ignored_filenames', []), true)
            || str_starts_with($filename, '.')
            || str_ends_with(strtolower($filename), '.tmp')) {
            return ['ignored', 'excluded', false, 'Ignored runtime or temporary file.'];
        }

        $parts = explode('/', strtolower($normalized));
        if (array_intersect($parts, (array) config('storage_migration.ignored_path_parts', [])) !== []) {
            return ['ignored', 'excluded', false, 'Ignored Laravel runtime path.'];
        }

        foreach ((array) config('storage_migration.categories', []) as $name => $category) {
            $prefix = (string) ($category['prefix'] ?? '');
            if ($prefix !== '' && str_starts_with($normalized, $prefix)) {
                $visibility = (string) ($category['visibility'] ?? 'public');
                if ($visibility === 'excluded') {
                    return [$name, $visibility, false, 'Video delivery is managed by NBX/Teletyde and is excluded from Laravel asset migration.'];
                }

                return [$name, $visibility, true, null];
            }
        }

        return ['unclassified', 'excluded', false, 'Unclassified file: review before adding it to an eligible category.'];
    }
}
