<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionGroup extends Model
{
    protected $guarded = [];

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function members()
    {
        return $this->hasMany(SubscriptionGroupMember::class);
    }
}
