<?php

namespace App\Services\Storage;

use App\Models\ManagedStorageTarget;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Central lookup for the logical storage targets Portal knows about.
 * NBX has its own equivalent registry backed by its own config/env — the
 * two only need to agree on the logical keys, never on credentials.
 */
class StorageTargetRegistry
{
    /** @var array<string, StorageTarget>|null */
    private ?array $targets = null;

    /**
     * @return array<string, StorageTarget>
     */
    public function all(): array
    {
        if ($this->targets !== null) {
            return $this->targets;
        }

        $this->targets = [];

        foreach ((array) config('storage_targets.targets', []) as $key => $targetConfig) {
            $targetConfig = (array) $targetConfig;
            if ($key === $this->legacyKey()) {
                $targetConfig = $this->withLiveLegacyOverrides($targetConfig);
            }
            $this->targets[$key] = StorageTarget::fromConfig($key, $targetConfig);
        }

        // Static Contabo/R2 targets remain environment-backed, while this
        // database layer lets an administrator add another S3-compatible
        // bucket without a code or schema deployment. A managed key cannot
        // replace an existing configured key.
        foreach ($this->managedTargets() as $target) {
            if (isset($this->targets[$target->key])) {
                continue;
            }

            config(['filesystems.disks.'.$target->diskName() => $target->diskConfig()]);
            // Do not forcibly evict an already-resolved adapter here. In the
            // normal PHP-FPM lifecycle this config is rebuilt per request;
            // retaining the adapter also avoids interrupting an in-flight
            // migration/upload when the registry is consulted again.
            $this->targets[$target->key] = StorageTarget::fromConfig($target->key, $target->targetConfig());
        }

        return $this->targets;
    }

    /**
     * The legacy target's dynamic fields historically read
     * config('services.contabo_object_storage.*') LIVE on every call (never
     * cached), so runtime config mutations (tests, admin tooling) took
     * effect immediately. Preserve that: prefer the live legacy config over
     * the CONTABO_NBX_* value only when that field was not configured. The
     * decision is captured in config/storage_targets.php while configuration
     * is built, rather than consulting env() at request time; this remains
     * correct under `php artisan config:cache`.
     */
    private function withLiveLegacyOverrides(array $targetConfig): array
    {
        // "enabled" is intentionally NOT live-linked: it's a boot-time
        // operator decision (CONTABO_NBX_ENABLED / CONTABO_OBJECT_STORAGE_
        // ENABLED), and unlike the identity/URL fields below nothing in the
        // app needs to flip it at runtime — doing so would also make this
        // registry's own config(['storage_targets....enabled' => ...])
        // overrides (used in tests) unpredictably win or lose depending on
        // which config key happened to be touched last.
        $fields = [
            'disk' => 'services.contabo_object_storage.disk',
            'bucket' => 'services.contabo_object_storage.bucket',
            'endpoint' => 'services.contabo_object_storage.endpoint',
            'public_url' => 'services.contabo_object_storage.public_url',
            'path_prefix' => 'services.contabo_object_storage.path_prefix',
        ];
        $runtimeOverrides = (array) ($targetConfig['legacy_runtime_overrides'] ?? []);

        foreach ($fields as $field => $source) {
            if (! ($runtimeOverrides[$field] ?? false)) {
                continue;
            }

            $liveValue = config($source);
            if ($liveValue !== null && $liveValue !== '') {
                $targetConfig[$field] = $liveValue;
            }
        }

        return $targetConfig;
    }

    /**
     * @return array<string, StorageTarget>
     */
    public function enabled(): array
    {
        return array_filter($this->all(), fn (StorageTarget $target) => $target->enabled);
    }

    public function find(string $key): ?StorageTarget
    {
        return $this->all()[$key] ?? null;
    }

    public function findOrFail(string $key): StorageTarget
    {
        $target = $this->find($key);

        if ($target === null) {
            throw new StorageTargetException("Unknown storage target key: [{$key}].");
        }

        return $target;
    }

    public function legacyKey(): string
    {
        return (string) config('storage_targets.legacy_target_key', 'contabo_nbx');
    }

    public function legacyTarget(): StorageTarget
    {
        return $this->findOrFail($this->legacyKey());
    }

    public function isAutoKey(?string $key): bool
    {
        return $key === null || $key === '' || $key === 'auto';
    }

    /**
     * Resolve any incoming key (including legacy literals like "contabo",
     * null, or "auto") down to a concrete stored key, WITHOUT performing
     * automatic selection. Use AutomaticStorageSelector for "auto".
     */
    public function normalizeStoredKey(?string $key): string
    {
        if ($key === null || $key === '' || $key === 'contabo') {
            return $this->legacyKey();
        }

        return $key;
    }

    public function selectOptions(): array
    {
        $options = ['auto' => 'Automatic — Recommended'];

        foreach ($this->all() as $target) {
            $options[$target->key] = $target->label;
        }

        return $options;
    }

    /**
     * Labels designed for operational forms where the operator needs to see
     * the actual provider and bucket, not an opaque Laravel disk alias.
     * Disabled/read-only targets stay visible so a missing configuration is
     * diagnosable rather than disappearing from a select field.
     *
     * @return array<string, string>
     */
    public function migrationSelectOptions(): array
    {
        $options = [];

        foreach ($this->all() as $target) {
            $disk = (array) config('filesystems.disks.'.$target->disk, []);
            $hasCredentials = filled($disk['key'] ?? null) && filled($disk['secret'] ?? null);
            $state = ! $target->enabled
                ? 'disabled'
                : (! $target->writable ? 'read-only' : ($hasCredentials ? 'ready' : 'credentials missing'));
            $options[$target->key] = "{$target->label} · {$target->provider} · {$target->bucket} · {$state}";
        }

        return $options;
    }

    public function disk(StorageTarget $target)
    {
        return Storage::disk($target->disk);
    }

    /** @return array<int, ManagedStorageTarget> */
    private function managedTargets(): array
    {
        try {
            if (! Schema::hasTable('managed_storage_targets')) {
                return [];
            }

            return ManagedStorageTarget::query()->orderBy('priority', 'desc')->orderBy('key')->get()->all();
        } catch (\Throwable) {
            // A temporary database outage must not make the environment-based
            // Contabo/R2 targets disappear from media forms.
            return [];
        }
    }
}
