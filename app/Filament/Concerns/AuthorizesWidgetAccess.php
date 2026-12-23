<?php

namespace App\Filament\Concerns;

use App\Support\AdminPermissionRegistry;

trait AuthorizesWidgetAccess
{
    public static function canView(): bool
    {
        return auth()->user()?->hasPermission(AdminPermissionRegistry::widgetPermission(static::class)) ?? false;
    }
}
