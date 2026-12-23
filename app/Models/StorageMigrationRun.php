<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StorageMigrationRun extends Model
{
    protected $fillable = [
        'source_disk', 'public_destination_target_key', 'private_destination_target_key',
        'public_destination_disk', 'private_destination_disk',
        'status', 'options', 'total_files', 'eligible_files', 'processed_files',
        'successful_files', 'failed_files', 'skipped_files', 'total_bytes',
        'transferred_bytes', 'started_at', 'completed_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(StorageMigrationItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
