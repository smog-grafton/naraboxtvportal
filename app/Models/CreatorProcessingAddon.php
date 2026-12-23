<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CreatorProcessingAddon extends Model
{
    protected $fillable = [
        'name', 'slug', 'description', 'price_minor', 'processing_profile_id',
        'storage_multiplier', 'is_enabled', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'price_minor' => 'integer',
            'storage_multiplier' => 'decimal:2',
            'is_enabled' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function processingProfile(): BelongsTo
    {
        return $this->belongsTo(CreatorProcessingProfile::class, 'processing_profile_id');
    }

    public function assistanceRequests(): HasMany
    {
        return $this->hasMany(CreatorAssistanceRequest::class);
    }
}
