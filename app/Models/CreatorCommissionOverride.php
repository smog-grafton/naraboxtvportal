<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Validation\ValidationException;

class CreatorCommissionOverride extends Model
{
    protected $fillable = [
        'user_id', 'content_type', 'content_id', 'creator_share_bps', 'narabox_share_bps',
        'reason', 'is_active', 'effective_from', 'effective_until', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'creator_share_bps' => 'integer',
            'narabox_share_bps' => 'integer',
            'is_active' => 'boolean',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function content(): MorphTo
    {
        return $this->morphTo();
    }

    public function scopeEffective(Builder $query, ?\DateTimeInterface $at = null): Builder
    {
        $at ??= now();

        return $query->where('is_active', true)
            ->where(fn (Builder $dates) => $dates->whereNull('effective_from')->orWhere('effective_from', '<=', $at))
            ->where(fn (Builder $dates) => $dates->whereNull('effective_until')->orWhere('effective_until', '>=', $at));
    }

    protected static function booted(): void
    {
        static::saving(function (CreatorCommissionOverride $override): void {
            if ((int) $override->creator_share_bps + (int) $override->narabox_share_bps !== 10_000) {
                throw ValidationException::withMessages([
                    'creator_share_bps' => ['Creator and NaraBox shares must total 100%.'],
                ]);
            }
        });
    }
}
