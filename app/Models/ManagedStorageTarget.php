<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Administrator-managed S3-compatible target. Credentials are encrypted at
 * rest with APP_KEY and are never returned by the API or rendered in tables.
 */
class ManagedStorageTarget extends Model
{
    protected $fillable = [
        'key', 'label', 'provider', 'endpoint', 'region', 'bucket', 'public_url',
        'path_prefix', 'access_key', 'secret_key', 'use_path_style_endpoint',
        'enabled', 'writable', 'priority', 'capacity_bytes', 'reserve_percent',
        'known_used_bytes', 'known_used_at',
    ];

    protected function casts(): array
    {
        return [
            'access_key' => 'encrypted',
            'secret_key' => 'encrypted',
            'use_path_style_endpoint' => 'boolean',
            'enabled' => 'boolean',
            'writable' => 'boolean',
            'priority' => 'integer',
            'capacity_bytes' => 'integer',
            'reserve_percent' => 'float',
            'known_used_bytes' => 'integer',
            'known_used_at' => 'datetime',
        ];
    }

    public function diskName(): string
    {
        return 'managed_storage_'.str_replace('-', '_', $this->key);
    }

    /** @return array<string, mixed> */
    public function targetConfig(): array
    {
        return [
            'label' => $this->label,
            'provider' => $this->provider,
            'disk' => $this->diskName(),
            'endpoint' => $this->endpoint,
            'region' => $this->region,
            'bucket' => $this->bucket,
            'public_url' => $this->public_url,
            'path_prefix' => $this->path_prefix,
            'enabled' => $this->enabled,
            'writable' => $this->writable,
            'priority' => $this->priority,
            'capacity_bytes' => $this->capacity_bytes,
            'reserve_percent' => $this->reserve_percent,
            'known_used_bytes' => $this->known_used_bytes,
            'known_used_at' => $this->known_used_at?->toDateTimeString(),
        ];
    }

    /** @return array<string, mixed> */
    public function diskConfig(): array
    {
        return [
            'driver' => 's3',
            'key' => $this->access_key,
            'secret' => $this->secret_key,
            'region' => $this->region,
            'bucket' => $this->bucket,
            'url' => $this->public_url,
            'endpoint' => $this->endpoint,
            'use_path_style_endpoint' => $this->use_path_style_endpoint,
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ];
    }

    /** @return array<string, mixed> */
    public function teletydeConfig(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'provider' => $this->provider,
            'endpoint' => $this->endpoint,
            'region' => $this->region,
            'bucket' => $this->bucket,
            'public_url' => $this->public_url,
            'path_prefix' => $this->path_prefix,
            'access_key_id' => $this->access_key,
            'secret_access_key' => $this->secret_key,
            'use_path_style_endpoint' => $this->use_path_style_endpoint,
            'enabled' => $this->enabled,
            'writable' => $this->writable,
            'priority' => $this->priority,
            'capacity_bytes' => $this->capacity_bytes,
            'reserve_percent' => $this->reserve_percent,
            'known_used_bytes' => $this->known_used_bytes,
        ];
    }
}
