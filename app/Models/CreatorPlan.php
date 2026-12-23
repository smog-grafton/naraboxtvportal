<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class CreatorPlan extends Model
{
    protected $fillable = [
        'name', 'slug', 'monthly_price_minor', 'creator_share_bps', 'narabox_share_bps',
        'processing_priority', 'default_processing_profile_id', 'active_title_limit',
        'concurrent_processing_limit', 'storage_allowance_bytes', 'advanced_analytics',
        'campaign_tools', 'enhanced_processing_eligibility', 'managed_assistance_eligibility',
        'is_active', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'monthly_price_minor' => 'integer',
            'creator_share_bps' => 'integer',
            'narabox_share_bps' => 'integer',
            'active_title_limit' => 'integer',
            'concurrent_processing_limit' => 'integer',
            'storage_allowance_bytes' => 'integer',
            'advanced_analytics' => 'boolean',
            'campaign_tools' => 'boolean',
            'enhanced_processing_eligibility' => 'boolean',
            'managed_assistance_eligibility' => 'boolean',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function processingProfile(): BelongsTo
    {
        return $this->belongsTo(CreatorProcessingProfile::class, 'default_processing_profile_id');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(CreatorSubscription::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    protected static function booted(): void
    {
        static::saving(function (CreatorPlan $plan): void {
            if ((int) $plan->creator_share_bps + (int) $plan->narabox_share_bps !== 10_000) {
                throw ValidationException::withMessages([
                    'creator_share_bps' => ['Creator and NaraBox shares must total 100%.'],
                ]);
            }
        });
    }
}
