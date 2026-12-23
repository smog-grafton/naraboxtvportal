<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class CreatorAssistanceRequest extends Model
{
    protected $fillable = [
        'user_id', 'creator_assistance_service_id', 'content_type', 'content_id', 'vj_id',
        'creator_processing_addon_id', 'title', 'year', 'telegram_url', 'video_url', 'notes',
        'requested_monetization', 'subscription_plan_ids', 'fee_minor', 'status', 'admin_notes',
        'reviewed_by', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'requested_monetization' => 'array',
            'subscription_plan_ids' => 'array',
            'fee_minor' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(CreatorAssistanceService::class, 'creator_assistance_service_id');
    }

    public function vj(): BelongsTo
    {
        return $this->belongsTo(VJ::class);
    }

    public function processingAddon(): BelongsTo
    {
        return $this->belongsTo(CreatorProcessingAddon::class, 'creator_processing_addon_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function content(): MorphTo
    {
        return $this->morphTo();
    }
}
