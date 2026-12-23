<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionGrant extends Model
{
    protected $fillable = [
        'user_id', 'subscription_plan_id', 'subscription_id', 'actor_user_id',
        'grant_type', 'origin', 'idempotency_key', 'external_reference', 'reason',
        'administrative_notes', 'previous_entitlement', 'resulting_entitlement',
        'starts_at', 'expires_at', 'revoked_at', 'revoked_by', 'revocation_reason',
    ];

    protected function casts(): array
    {
        return [
            'previous_entitlement' => 'array',
            'resulting_entitlement' => 'array',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function plan(): BelongsTo { return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id'); }
    public function subscription(): BelongsTo { return $this->belongsTo(UserSubscription::class, 'subscription_id'); }
    public function actor(): BelongsTo { return $this->belongsTo(User::class, 'actor_user_id'); }
}
