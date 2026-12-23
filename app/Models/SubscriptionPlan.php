<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlan extends Model
{
    protected $fillable = [
        'device_pairing_enabled', 'max_linked_devices', 'max_concurrent_streams',
        'subscription_sharing_enabled', 'max_shared_members',
        'name',
        'slug',
        'description',
        'artwork_path',
        'duration_days',
        'price',
        'features',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'device_pairing_enabled' => 'boolean', 'subscription_sharing_enabled' => 'boolean',
            'max_linked_devices' => 'integer', 'max_concurrent_streams' => 'integer', 'max_shared_members' => 'integer',
            'duration_days' => 'integer',
            'price' => 'decimal:2',
            'features' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function userSubscriptions(): HasMany
    {
        return $this->hasMany(UserSubscription::class);
    }
}
