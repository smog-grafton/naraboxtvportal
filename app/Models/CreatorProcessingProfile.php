<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CreatorProcessingProfile extends Model
{
    protected $fillable = [
        'name', 'slug', 'maximum_resolution', 'fast_start', 'hls_enabled',
        'enhanced_streaming', 'encoder_options', 'is_creator_default', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'maximum_resolution' => 'integer',
            'fast_start' => 'boolean',
            'hls_enabled' => 'boolean',
            'enhanced_streaming' => 'boolean',
            'encoder_options' => 'array',
            'is_creator_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function plans(): HasMany
    {
        return $this->hasMany(CreatorPlan::class, 'default_processing_profile_id');
    }

    public function addons(): HasMany
    {
        return $this->hasMany(CreatorProcessingAddon::class, 'processing_profile_id');
    }
}
