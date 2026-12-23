<?php

namespace App\Console\Commands;

use App\Services\ContaboObjectStorageService;
use App\Services\Storage\StorageTargetRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class DiagnoseStorageTargets extends Command
{
    protected $signature = 'storage:diagnose-targets
        {--url=* : Public object URL to resolve against the configured targets (repeatable)}
        {--verify : Issue a minimal provider HEAD/existence check for each resolved URL}';

    protected $description = 'Safely diagnose object-storage target configuration without printing secrets or signed URLs';

    public function handle(StorageTargetRegistry $targets, ContaboObjectStorageService $storage): int
    {
        $urls = array_values(array_filter(array_map(
            static fn ($url): string => trim((string) $url),
            (array) $this->option('url')
        )));
        $rows = [];
        $hasFailure = false;

        foreach ($targets->all() as $target) {
            $service = $target->key === $targets->legacyKey()
                ? $storage
                : $storage->forTarget($target->key);
            $disk = (array) config('filesystems.disks.'.$service->diskName(), []);
            $configured = $service->isConfigured();
            $status = $configured ? 'ready' : 'not configured';
            $resolution = '-';

            if (! $configured && $target->enabled) {
                $hasFailure = true;
            }

            foreach ($urls as $url) {
                if (! $service->isContaboPublicUrl($url)) {
                    continue;
                }

                $key = $service->objectKeyFromPublicUrl($url);
                if ($key === null) {
                    $resolution = 'recognised; object key missing';
                    $hasFailure = true;
                    continue;
                }

                $resolution = 'recognised; key resolved';
                if (! $configured) {
                    $resolution .= '; cannot sign';
                    $hasFailure = true;
                    continue;
                }

                try {
                    // Deliberately discard the returned signed URL. Signing
                    // tests local configuration only; it does not prove that
                    // the object exists or credentials are accepted remotely.
                    Storage::disk($service->diskName())->temporaryUrl($key, now()->addMinutes(5));
                    $resolution .= '; temporary URL generated';
                } catch (\Throwable $exception) {
                    $resolution .= '; signing failed';
                    $hasFailure = true;
                    continue;
                }

                if ((bool) $this->option('verify')) {
                    try {
                        $exists = Storage::disk($service->diskName())->exists($key);
                        $resolution .= $exists ? '; provider object found' : '; provider object missing';
                        $hasFailure = $hasFailure || ! $exists;
                    } catch (\Throwable) {
                        $resolution .= '; provider check failed';
                        $hasFailure = true;
                    }
                }
            }

            $rows[] = [
                $target->key,
                $target->enabled ? 'enabled' : 'disabled',
                $service->diskName(),
                $target->bucket,
                $disk['key'] ?? null ? 'present' : 'missing',
                $disk['secret'] ?? null ? 'present' : 'missing',
                $status,
                $resolution,
            ];

            if (! $configured && $target->enabled) {
                $this->warn("{$target->key}: ".$service->configurationError());
            }
        }

        $this->table(
            ['Target', 'State', 'Disk', 'Bucket', 'Access key', 'Secret', 'Configuration', 'URL resolution'],
            $rows,
        );

        if ($urls !== []) {
            $this->line('Temporary URLs are intentionally not printed. --verify performs only an object existence request, never a media download.');
        }

        return $hasFailure ? self::FAILURE : self::SUCCESS;
    }
}
