<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionGroupMember extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['joined_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    public function group()
    {
        return $this->belongsTo(SubscriptionGroup::class, 'subscription_group_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
