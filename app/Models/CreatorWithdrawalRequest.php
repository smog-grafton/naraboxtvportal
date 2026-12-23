<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CreatorWithdrawalRequest extends Model
{
    protected $fillable = [
        'user_id',
        'beneficiary_type',
        'payout_method_id',
        'amount',
        'status',
        'reference',
        'requested_at',
        'approved_by',
        'approved_at',
        'processed_at',
        'failure_reason',
        'admin_notes',
        'gateway_used',
        'gateway_reference',
        'meta',
        'amount_minor',
        'currency',
        'idempotency_key',
        'provider_status',
        'last_reconciled_at',
        'provider_confirmed_at',
        'fee_type',
        'fee_rate_bps',
        'fee_amount_minor',
        'net_amount_minor',
        'payout_snapshot',
        'external_id',
        'manual_payment_amount_minor',
        'manual_payment_method',
        'manual_payment_reference',
        'manual_paid_by',
        'manual_paid_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'requested_at' => 'datetime',
            'approved_at' => 'datetime',
            'processed_at' => 'datetime',
            'meta' => 'array',
            'last_reconciled_at' => 'datetime',
            'provider_confirmed_at' => 'datetime',
            'fee_rate_bps' => 'integer',
            'fee_amount_minor' => 'integer',
            'net_amount_minor' => 'integer',
            'payout_snapshot' => 'encrypted:array',
            'manual_payment_amount_minor' => 'integer',
            'manual_paid_at' => 'datetime',
        ];
    }

    public const STATUS_PENDING = 'pending';
    public const STATUS_UNDER_REVIEW = 'under_review';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PAID = 'paid';
    public const STATUS_FAILED = 'failed';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_DISBURSEMENT_PENDING = 'disbursement_pending';
    public const STATUS_SENT_TO_VENDOR = 'sent_to_vendor';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payoutMethod(): BelongsTo
    {
        return $this->belongsTo(CreatorPayoutMethod::class, 'payout_method_id');
    }

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function payoutAttempts(): HasMany
    {
        return $this->hasMany(CreatorPayoutAttempt::class, 'withdrawal_request_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(CreatorWithdrawalAllocation::class, 'withdrawal_request_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isPartnerWithdrawal(): bool
    {
        return $this->beneficiary_type === 'partner';
    }

    public function isCancellable(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_UNDER_REVIEW]);
    }

    public function grossAmountMinor(): int
    {
        return (int) ($this->amount_minor ?? \App\Services\MoneyService::toMinor((string) $this->amount));
    }

    public function feeAmountMinor(): int
    {
        return max(0, (int) ($this->fee_amount_minor ?? 0));
    }

    public function netAmountMinor(): int
    {
        $net = (int) ($this->net_amount_minor ?? 0);

        return $net > 0 ? $net : max(0, $this->grossAmountMinor() - $this->feeAmountMinor());
    }
}
