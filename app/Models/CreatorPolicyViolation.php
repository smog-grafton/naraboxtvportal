<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreatorPolicyViolation extends Model
{
    protected $fillable = [
        'user_id', 'title', 'reason', 'strikes', 'status', 'suspension_ends_at',
        'resolved_at', 'issued_by',
    ];

    protected function casts(): array
    {
        return ['strikes' => 'integer', 'suspension_ends_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}
