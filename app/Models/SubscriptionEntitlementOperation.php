<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionEntitlementOperation extends Model
{
    protected $fillable = [
        'user_id', 'user_subscription_id', 'payment_transaction_id', 'subscription_grant_id',
        'operation_type', 'operation_key', 'purchased_duration_days', 'payment_amount',
        'currency', 'plan_snapshot', 'previous_started_at', 'previous_expires_at',
        'resulting_started_at', 'resulting_expires_at', 'fulfilled_at',
    ];

    protected function casts(): array
    {
        return [
            'plan_snapshot' => 'array',
            'previous_started_at' => 'datetime',
            'previous_expires_at' => 'datetime',
            'resulting_started_at' => 'datetime',
            'resulting_expires_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'payment_amount' => 'decimal:2',
        ];
    }

    public function subscription(): BelongsTo { return $this->belongsTo(UserSubscription::class, 'user_subscription_id'); }
    public function transaction(): BelongsTo { return $this->belongsTo(PaymentTransaction::class, 'payment_transaction_id'); }
    public function grant(): BelongsTo { return $this->belongsTo(SubscriptionGrant::class, 'subscription_grant_id'); }
}
