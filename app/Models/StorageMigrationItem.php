<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StorageMigrationItem extends Model
{
    public const PENDING = 'pending';

    public const QUEUED = 'queued';

    public const MIGRATING = 'migrating';

    public const MIGRATED = 'migrated';

    public const VERIFIED = 'verified';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    protected $fillable = [
        'storage_migration_run_id', 'source_disk', 'destination_target_key', 'destination_disk', 'category',
        'visibility', 'source_path', 'destination_path', 'file_size', 'checksum',
        'status', 'verification_status', 'attempts', 'last_error', 'migrated_at', 'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'attempts' => 'integer',
            'migrated_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(StorageMigrationRun::class, 'storage_migration_run_id');
    }
}
