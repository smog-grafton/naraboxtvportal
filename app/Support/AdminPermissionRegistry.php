<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AdminPermissionRegistry
{
    public const ACCESS_ADMIN = 'admin.access';

    public const MANAGE_USER_ROLES = 'admin.users.manage-roles';

    public const MANAGE_USER_SUBSCRIPTIONS = 'admin.users.manage-subscriptions';

    public const MANAGE_USER_SECURITY = 'admin.users.manage-security';

    public const MANAGE_PARTNER_FINANCE = 'admin.partners.manage-finance';

    public const OPERATE_CONTENT = 'admin.operations.content';

    public const OPERATE_SYSTEM = 'admin.operations.system';

    public const OPERATE_FINANCE = 'admin.operations.finance';

    /** @var array<class-string<Model>, class-string>|null */
    private static ?array $resourcesByModel = null;

    /**
     * @return array<int, array{name: string, display_name: string, group: string, description: string}>
     */
    public static function definitions(): array
    {
        $definitions = [
            self::definition(self::ACCESS_ADMIN, 'Access admin panel', 'Admin access', 'Allows this role to sign in to the Filament administration panel.'),
            self::definition(self::MANAGE_USER_ROLES, 'Users: Assign roles', 'Sensitive actions', 'Allows changing a user\'s role. Keep this permission restricted to trusted administrators.'),
            self::definition(self::MANAGE_USER_SUBSCRIPTIONS, 'Users: Manage subscriptions', 'Sensitive actions', 'Allows viewing and changing user plans, plan status, and renewal dates.'),
            self::definition(self::MANAGE_USER_SECURITY, 'Users: Manage account security', 'Sensitive actions', 'Allows suspending, banning, restoring, blocking, and signing users out.'),
            self::definition(self::MANAGE_PARTNER_FINANCE, 'Partners: Manage financial terms', 'Sensitive actions', 'Allows viewing and changing partner commissions, earnings, balances, and payout terms.'),
            self::definition(self::OPERATE_CONTENT, 'Operations: Content and playback commands', 'Operations', 'Allows content-source diagnosis, playback repair, CDN/NBX synchronization, and download synchronization.'),
            self::definition(self::OPERATE_SYSTEM, 'Operations: Queue controls', 'Operations', 'Allows running and restarting application queues.'),
            self::definition(self::OPERATE_FINANCE, 'Operations: Financial commands', 'Operations', 'Allows payment reconciliation and subscription-expiration commands.'),
        ];

        foreach (self::resourceClasses() as $resourceClass) {
            $label = self::componentLabel($resourceClass, 'Resource');

            foreach (['view', 'create', 'update', 'delete'] as $action) {
                $definitions[] = self::definition(
                    self::resourcePermission($resourceClass, $action),
                    "{$label}: ".Str::headline($action),
                    'Resources',
                    "Allows the {$action} action for {$label} in the admin panel."
                );
            }
        }

        foreach (self::pageClasses() as $pageClass) {
            $label = self::componentLabel($pageClass, 'Page');
            $definitions[] = self::definition(
                self::pagePermission($pageClass),
                "{$label}: View page",
                'Pages',
                "Allows access to the {$label} admin page."
            );
        }

        foreach (self::widgetClasses() as $widgetClass) {
            $label = self::componentLabel($widgetClass, 'Widget');
            $definitions[] = self::definition(
                self::widgetPermission($widgetClass),
                "{$label}: View widget",
                'Dashboard widgets',
                "Shows the {$label} widget on the admin dashboard."
            );
        }

        return collect($definitions)->keyBy('name')->sortKeys()->values()->all();
    }

    public static function resourcePermission(string $resourceClass, string $action): string
    {
        return 'admin.resource.'.self::componentKey($resourceClass, 'Resource').'.'.$action;
    }

    public static function pagePermission(string $pageClass): string
    {
        return 'admin.page.'.self::componentKey($pageClass, 'Page').'.view';
    }

    public static function widgetPermission(string $widgetClass): string
    {
        return 'admin.widget.'.self::componentKey($widgetClass, 'Widget').'.view';
    }

    public static function permissionForGate(string $ability, mixed $target): ?string
    {
        $action = match ($ability) {
            'viewAny', 'view' => 'view',
            'create', 'replicate' => 'create',
            'update', 'reorder', 'restore', 'restoreAny' => 'update',
            'delete', 'deleteAny', 'forceDelete', 'forceDeleteAny' => 'delete',
            default => null,
        };

        if ($action === null || $target === null) {
            return null;
        }

        $modelClass = is_object($target) ? $target::class : (is_string($target) ? $target : null);
        $resourceClass = $modelClass ? self::resourcesByModel()[$modelClass] ?? null : null;

        return $resourceClass ? self::resourcePermission($resourceClass, $action) : null;
    }

    /** @return array<int, class-string> */
    public static function resourceClasses(): array
    {
        return self::classesIn(app_path('Filament/Resources'), 'App\\Filament\\Resources', 'Resource');
    }

    /** @return array<int, class-string> */
    public static function pageClasses(): array
    {
        return self::classesIn(app_path('Filament/Pages'), 'App\\Filament\\Pages', '');
    }

    /** @return array<int, class-string> */
    public static function widgetClasses(): array
    {
        return self::classesIn(app_path('Filament/Widgets'), 'App\\Filament\\Widgets', 'Widget');
    }

    /** @return array<class-string<Model>, class-string> */
    private static function resourcesByModel(): array
    {
        if (self::$resourcesByModel !== null) {
            return self::$resourcesByModel;
        }

        self::$resourcesByModel = [];

        foreach (self::resourceClasses() as $resourceClass) {
            $modelClass = $resourceClass::getModel();

            if (is_a($modelClass, Model::class, true)) {
                self::$resourcesByModel[$modelClass] = $resourceClass;
            }
        }

        return self::$resourcesByModel;
    }

    /** @return array<int, class-string> */
    private static function classesIn(string $directory, string $namespace, string $requiredSuffix): array
    {
        $classes = [];

        foreach (glob($directory.'/*.php') ?: [] as $file) {
            $baseName = pathinfo($file, PATHINFO_FILENAME);

            if ($requiredSuffix !== '' && ! str_ends_with($baseName, $requiredSuffix)) {
                continue;
            }

            $class = $namespace.'\\'.$baseName;

            if (class_exists($class)) {
                $classes[] = $class;
            }
        }

        sort($classes);

        return $classes;
    }

    private static function componentKey(string $class, string $suffix): string
    {
        $baseName = class_basename($class);

        if ($suffix !== '' && str_ends_with($baseName, $suffix)) {
            $baseName = substr($baseName, 0, -strlen($suffix));
        }

        return Str::lower($baseName);
    }

    private static function componentLabel(string $class, string $suffix): string
    {
        $baseName = class_basename($class);

        if ($suffix !== '' && str_ends_with($baseName, $suffix)) {
            $baseName = substr($baseName, 0, -strlen($suffix));
        }

        return trim((string) preg_replace(
            '/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/',
            ' ',
            $baseName
        ));
    }

    /** @return array{name: string, display_name: string, group: string, description: string} */
    private static function definition(string $name, string $displayName, string $group, string $description): array
    {
        return [
            'name' => $name,
            'display_name' => $displayName,
            'group' => $group,
            'description' => $description,
        ];
    }
}
