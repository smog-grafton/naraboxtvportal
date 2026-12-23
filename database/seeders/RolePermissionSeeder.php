<?php

namespace Database\Seeders;

use App\Filament\Pages\NbxCatalogRecoveryPage;
use App\Filament\Resources\ContentTemplateResource;
use App\Filament\Resources\ActorResource;
use App\Filament\Resources\CommentResource;
use App\Filament\Resources\ContentRequestResource;
use App\Filament\Resources\CreatorApplicationResource;
use App\Filament\Resources\EpisodeResource;
use App\Filament\Resources\GenreResource;
use App\Filament\Resources\HeroSlideResource;
use App\Filament\Resources\MediaLibraryResource;
use App\Filament\Resources\MediaPlaybackReportResource;
use App\Filament\Resources\MovieResource;
use App\Filament\Resources\PartnerResource;
use App\Filament\Resources\SeasonResource;
use App\Filament\Resources\TelegramImportResource;
use App\Filament\Resources\TVShowResource;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\VJClaimRequestResource;
use App\Filament\Resources\VJResource;
use App\Filament\Widgets\OpsCommandCenterWidget;
use App\Filament\Widgets\PlatformOverviewWidget;
use App\Filament\Widgets\QuickAccessWidget;
use App\Models\Permission;
use App\Models\Role;
use App\Support\AdminPermissionRegistry;
use Illuminate\Database\Seeder;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            ['name' => 'admin', 'display_name' => 'Administrator', 'description' => 'Full system access'],
            ['name' => 'vj', 'display_name' => 'Video Jockey', 'description' => 'Content translator and narrator'],
            ['name' => 'customer', 'display_name' => 'Customer', 'description' => 'Regular viewer and subscriber'],
            ['name' => 'media_library', 'display_name' => 'Movie Library', 'description' => 'Media library or studio creator account'],
            ['name' => 'movie_manager', 'display_name' => 'Movie Manager', 'description' => 'Manages catalog content, creators, partners, users, and playback reports without catalog deletion or financial access'],
        ];

        foreach ($roles as $attributes) {
            Role::query()->firstOrCreate(['name' => $attributes['name']], $attributes);
        }

        foreach (AdminPermissionRegistry::definitions() as $definition) {
            Permission::query()->updateOrCreate(
                ['name' => $definition['name']],
                [
                    'display_name' => $definition['display_name'],
                    'group' => $definition['group'],
                    'description' => $definition['description'],
                ]
            );
        }

        $allPermissionIds = Permission::query()->pluck('id')->all();
        Role::query()->where('name', 'admin')->firstOrFail()->permissions()->syncWithoutDetaching($allPermissionIds);

        $movieManagerPermissions = [
            AdminPermissionRegistry::ACCESS_ADMIN,
            AdminPermissionRegistry::OPERATE_CONTENT,
            AdminPermissionRegistry::pagePermission(NbxCatalogRecoveryPage::class),
            AdminPermissionRegistry::widgetPermission(PlatformOverviewWidget::class),
            AdminPermissionRegistry::widgetPermission(QuickAccessWidget::class),
            AdminPermissionRegistry::widgetPermission(OpsCommandCenterWidget::class),
            ...$this->resourcePermissions(MovieResource::class, ['view', 'create', 'update']),
            ...$this->resourcePermissions(TVShowResource::class, ['view', 'create', 'update']),
            ...$this->resourcePermissions(SeasonResource::class, ['view', 'create', 'update']),
            ...$this->resourcePermissions(EpisodeResource::class, ['view', 'create', 'update']),
            ...$this->resourcePermissions(ActorResource::class, ['view', 'create', 'update']),
            ...$this->resourcePermissions(GenreResource::class, ['view', 'create', 'update']),
            ...$this->resourcePermissions(HeroSlideResource::class, ['view', 'create', 'update']),
            ...$this->resourcePermissions(VJResource::class, ['view', 'create', 'update']),
            ...$this->resourcePermissions(ContentTemplateResource::class, ['view', 'create', 'update']),
            ...$this->resourcePermissions(MediaLibraryResource::class, ['view', 'create', 'update']),
            ...$this->resourcePermissions(TelegramImportResource::class, ['view', 'update']),
            ...$this->resourcePermissions(MediaPlaybackReportResource::class, ['view', 'update', 'delete']),
            ...$this->resourcePermissions(UserResource::class, ['view', 'update']),
            ...$this->resourcePermissions(CommentResource::class, ['view', 'create', 'update', 'delete']),
            ...$this->resourcePermissions(ContentRequestResource::class, ['view', 'update']),
            ...$this->resourcePermissions(PartnerResource::class, ['view', 'create', 'update']),
            ...$this->resourcePermissions(VJClaimRequestResource::class, ['view', 'update']),
            ...$this->resourcePermissions(CreatorApplicationResource::class, ['view', 'update']),
        ];

        $movieManagerPermissionIds = Permission::query()
            ->whereIn('name', array_values(array_unique($movieManagerPermissions)))
            ->pluck('id')
            ->all();

        // Preserve any extra permissions an administrator may already have added.
        Role::query()->where('name', 'movie_manager')->firstOrFail()
            ->permissions()->syncWithoutDetaching($movieManagerPermissionIds);
    }

    /** @return array<int, string> */
    private function resourcePermissions(string $resourceClass, array $actions): array
    {
        return array_map(
            fn (string $action): string => AdminPermissionRegistry::resourcePermission($resourceClass, $action),
            $actions
        );
    }
}
