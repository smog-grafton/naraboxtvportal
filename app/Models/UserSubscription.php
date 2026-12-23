<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserSubscription extends Model
{
    protected $fillable = [
        'user_id',
        'subscription_plan_id',
        'transaction_id',
        'entitlement_source',
        'grant_id',
        'started_at',
        'expires_at',
        'revoked_at',
        'status',
        'auto_renew',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'auto_renew' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subscriptionPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['ACTIVE', 'SCHEDULED'], true)
            && $this->started_at !== null
            && $this->started_at->lte(now())
            && $this->expires_at !== null
            && $this->expires_at->gt(now());
    }

    public function grant(): BelongsTo
    {
        return $this->belongsTo(SubscriptionGrant::class, 'grant_id');
    }
}
