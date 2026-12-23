<?php

namespace App\Filament\Concerns;

use App\Support\AdminPermissionRegistry;

trait AuthorizesPageAccess
{
    public static function canAccess(): bool
    {
        return auth()->user()?->hasPermission(AdminPermissionRegistry::pagePermission(static::class)) ?? false;
    }
}
