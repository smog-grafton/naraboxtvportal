<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PartnerCommissionOverride extends Model
{
    public const BOOST = 'boost';

    public const REDUCTION = 'reduction';

    public const INACTIVE = 'inactive';

    protected $fillable = [
        'partner_id',
        'percentage_bps',
        'transaction_type',
        'kind',
        'starts_at',
        'ends_at',
        'status',
        'reason',
        'partner_note',
        'created_by',
        'ended_at',
        'ended_by',
        'end_reason',
    ];

    protected function casts(): array
    {
        return [
            'percentage_bps' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }

    /**
     * A change that was ended early still covers the payments that were started
     * while it was running, so an ended row counts up to `ended_at`.
     */
    public function scopeEffectiveAt(Builder $query, \DateTimeInterface $at, string $transactionType): Builder
    {
        return $query
            ->whereIn('status', ['active', 'ended'])
            ->where('starts_at', '<=', $at)
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', $at))
            ->where(fn (Builder $query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', $at))
            ->where(function (Builder $query) use ($transactionType): void {
                $query->whereNull('transaction_type')
                    ->orWhere('transaction_type', strtoupper($transactionType));
            });
    }

    /** Running now or still to start. */
    public function scopeOpen(Builder $query, ?\DateTimeInterface $at = null): Builder
    {
        return $query
            ->where('status', 'active')
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', $at ?? now()));
    }

    /** scheduled, running, finished, ended or cancelled */
    public function state(): string
    {
        return match (true) {
            $this->status !== 'active' => (string) $this->status,
            $this->starts_at?->isFuture() => 'scheduled',
            $this->ends_at !== null && $this->ends_at->isPast() => 'finished',
            default => 'running',
        };
    }
}
