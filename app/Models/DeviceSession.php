<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeviceSession extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return array_fill_keys(['issued_at', 'expires_at', 'last_refreshed_at', 'last_seen_at', 'revoked_at'], 'datetime');
    }

    public function device()
    {
        return $this->belongsTo(TvDevice::class, 'tv_device_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
