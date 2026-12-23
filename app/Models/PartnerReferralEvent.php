<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PartnerReferralEvent extends Model
{
    protected $fillable = [
        'partner_id', 'campaign_id', 'user_id', 'event_type',
        'visitor_key', 'anonymous_click_id', 'ip_hash', 'user_agent_hash',
        'referral_code', 'metadata', 'occurred_at', 'expires_at',
        'attribution_status',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'occurred_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(PartnerCampaign::class, 'campaign_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
