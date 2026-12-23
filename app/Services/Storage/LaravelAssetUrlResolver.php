<?php

namespace App\Services\Storage;

use App\Models\StorageMigrationItem;
use Illuminate\Support\Facades\Storage;

/**
 * Resolves Laravel-owned public assets while migration is in progress.
 * It never probes object storage on a request: verified tracking rows are the
 * source of truth, with the legacy local URL retained as a safe fallback.
 */
class LaravelAssetUrlResolver
{
    private ?StorageTarget $publicTarget = null;

    public function __construct(private readonly StorageTargetRegistry $targets) {}

    public function publicUrl(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        [$path, $external] = $this->canonicalPath($value);
        if ($external) {
            return $value;
        }

        if ((bool) config('storage_migration.resolver_enabled', false)) {
            $item = StorageMigrationItem::query()
                ->whereIn('source_disk', $this->knownLocalSourceDisks())
                ->where('source_path', $path)
                ->where('status', StorageMigrationItem::VERIFIED)
                ->first(['destination_target_key', 'destination_disk', 'destination_path']);
            if ($item?->destination_target_key && $item->destination_path) {
                try {
                    return $this->targets->findOrFail($item->destination_target_key)->publicObjectUrl($item->destination_path);
                } catch (\Throwable) {
                    // A removed target must not turn an otherwise working
                    // page into a 500. Keep the local URL as the fallback.
                }
            }
            // Compatibility for migrations made before logical target keys
            // existed. New migrations never take this path.
            if ($item?->destination_disk && $item->destination_path) {
                return $this->absolute(Storage::disk($item->destination_disk)->url($item->destination_path));
            }
        }

        // Assets which existed before the cutover remain readable from the
        // explicitly named legacy disk until their verified migration row is
        // available. New uploads never write there.
        $legacyDisk = (string) config('storage_migration.legacy_disk', 'legacy_public');
        if (Storage::disk($legacyDisk)->exists($path)) {
            return $this->absolute(Storage::disk($legacyDisk)->url($path));
        }

        // New uploads are written directly through Laravel's object-storage
        // public alias. Build the provider URL from the same target registry
        // rather than falling back to /storage on this server.
        try {
            // One page can show hundreds of images: look the bucket up once per
            // request (this class is request-scoped), not once per image.
            $this->publicTarget ??= app(LaravelAssetObjectStorageService::class)->targetFor('public');

            return $this->publicTarget->publicObjectUrl($path);
        } catch (\Throwable) {
            return $this->absolute(Storage::disk('public')->url($path));
        }
    }

    /** @return array{0: string, 1: bool} */
    private function canonicalPath(string $value): array
    {
        $value = trim($value);
        if (preg_match('~^https?://~i', $value)) {
            // Existing portal, CDN, and external image URLs are already
            // complete references. Do not rewrite them or issue remote
            // storage checks during normal catalogue requests.
            return ['', true];
        }

        $path = ltrim($value, '/');
        foreach (['storage/app/public/', 'public/storage/'] as $prefix) {
            if (str_starts_with($path, $prefix)) {
                $path = substr($path, strlen($prefix));
                break;
            }
        }
        // Historic rows use both `actors/image.jpg` and
        // `/storage/actors/image.jpg`. Remove storage prefixes exactly once
        // per occurrence so normalising a legacy value never produces
        // `/storage/storage/...` URLs.
        while (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }

        return [ltrim($path, '/'), false];
    }

    /** @return array<int, string> */
    private function knownLocalSourceDisks(): array
    {
        return array_values(array_unique(array_filter([
            (string) config('storage_migration.legacy_disk', 'legacy_public'),
            (string) config('storage_migration.source_disk', 'legacy_public'),
        ])));
    }

    private function absolute(string $url): string
    {
        return preg_match('~^https?://~i', $url) ? $url : url($url);
    }
}
