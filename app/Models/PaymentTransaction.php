<?php

namespace App\Models;

use App\Support\PaymentRequestFingerprint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class PaymentTransaction extends Model
{
    protected $fillable = [
        'user_id',
        'payment_gateway_id',
        'gateway_code',
        'type',
        'transactionable_type',
        'transactionable_id',
        'subscription_plan_id',
        'transaction_ref',
        'amount',
        'status',
        'local_status',
        'provider_status',
        'provider_status_code',
        'provider_status_message',
        'failure_reason',
        'gateway_transaction_id',
        'external_reference',
        'provider_code',
        'payer_phone',
        'payment_ip',
        'device_id',
        'risk_level',
        'security_flags',
        'idempotency_key',
        'access_granted_at',
        'fulfillment_status',
        'reconciliation_attempts',
        'last_reconciled_at',
        'next_reconciliation_at',
        'callback_received_at',
        'stale_at',
        'completed_at',
        'retry_of_transaction_id',
        'duplicate_of_transaction_id',
        'gateway_response',
        'raw_request',
        'raw_response',
        'raw_callback',
        'notes',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'gateway_response' => 'array',
            'raw_request' => 'array',
            'raw_response' => 'array',
            'raw_callback' => 'array',
            'meta' => 'array',
            'security_flags' => 'array',
            'access_granted_at' => 'datetime',
            'reconciliation_attempts' => 'integer',
            'last_reconciled_at' => 'datetime',
            'next_reconciliation_at' => 'datetime',
            'callback_received_at' => 'datetime',
            'stale_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (PaymentTransaction $transaction): void {
            if (app()->runningInConsole() || ! app()->bound('request')) {
                return;
            }
            $request = request();
            $transaction->payer_phone ??= $request->attributes->get('security_payer_phone');
            $transaction->payment_ip ??= $request->attributes->get('security_ip_address');
            $transaction->device_id ??= $request->attributes->get('security_device_id');
            $transaction->idempotency_key ??= $request->header('Idempotency-Key')
                ? mb_substr(trim((string) $request->header('Idempotency-Key')), 0, 128)
                : null;
            if ($transaction->idempotency_key) {
                $meta = $transaction->meta ?? [];
                $meta['idempotency_fingerprint'] ??= PaymentRequestFingerprint::fromRequest(
                    $request,
                    (string) $request->attributes->get('security_gateway', 'generic'),
                );
                $transaction->meta = $meta;
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function paymentGateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class);
    }

    public function transactionable(): MorphTo
    {
        return $this->morphTo();
    }

    public function subscriptionPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class, 'transaction_id');
    }

    public function retryOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'retry_of_transaction_id');
    }

    public function retriedBy(): HasMany
    {
        return $this->hasMany(self::class, 'retry_of_transaction_id');
    }

    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_transaction_id');
    }

    public function partnerEarning(): HasOne
    {
        return $this->hasOne(PartnerEarning::class, 'transaction_id')
            ->whereNotIn('status', ['reversed'])
            ->latestOfMany();
    }

    public function partnerEarnings(): HasMany
    {
        return $this->hasMany(PartnerEarning::class, 'transaction_id');
    }

    public function subscriptionEntitlementOperation(): HasOne
    {
        return $this->hasOne(SubscriptionEntitlementOperation::class, 'payment_transaction_id');
    }
}
