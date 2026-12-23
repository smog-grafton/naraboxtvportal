<?php

namespace Tests\Feature;

use App\Filament\Pages\FinancialSettingsPage;
use App\Filament\Pages\NbxCatalogRecoveryPage;
use App\Filament\Resources\FinancialSettingResource;
use App\Filament\Resources\MediaPlaybackReportResource;
use App\Filament\Resources\MovieResource;
use App\Filament\Resources\PaymentTransactionResource;
use App\Filament\Resources\RoleResource;
use App\Filament\Resources\TVShowResource;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\VJResource;
use App\Filament\Widgets\OpsCommandCenterWidget;
use App\Filament\Widgets\PlatformOverviewWidget;
use App\Filament\Widgets\RevenueStatsWidget;
use App\Models\MediaPlaybackReport;
use App\Models\Movie;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VJ;
use App\Support\AdminPermissionRegistry;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class AdminRolePermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_movie_manager_has_content_access_without_catalog_deletion_or_finance(): void
    {
        $manager = $this->userForRole('movie_manager');
        $this->actingAs($manager);

        $this->assertTrue($manager->canAccessPanel(Filament::getPanel('admin')));
        $this->assertTrue(MovieResource::canViewAny());
        $this->assertTrue(MovieResource::canCreate());
        $this->assertTrue(MovieResource::canEdit(new Movie));
        $this->assertFalse(MovieResource::canDelete(new Movie));
        $this->assertFalse(MovieResource::canDeleteAny());
        $this->assertTrue(TVShowResource::canCreate());
        $this->assertTrue(VJResource::canEdit(new VJ));
        $this->assertFalse(VJResource::canDelete(new VJ));

        $this->assertTrue(MediaPlaybackReportResource::canEdit(new MediaPlaybackReport));
        $this->assertTrue(MediaPlaybackReportResource::canDelete(new MediaPlaybackReport));

        $this->assertFalse(PaymentTransactionResource::canViewAny());
        $this->assertFalse(FinancialSettingResource::canViewAny());
        $this->assertFalse(RoleResource::canViewAny());
        $this->assertTrue(PlatformOverviewWidget::canView());
        $this->assertTrue(OpsCommandCenterWidget::canView());
        $this->assertFalse(RevenueStatsWidget::canView());
        $this->assertTrue(NbxCatalogRecoveryPage::canAccess());
        $this->assertFalse(FinancialSettingsPage::canAccess());

        $operations = new OpsCommandCenterWidget;
        $this->assertTrue($operations->diagnoseVideoSourcesAction()->isVisible());
        $this->assertFalse($operations->runQueueAction()->isVisible());
        $this->assertFalse($operations->reconcilePaymentsAction()->isVisible());

        $this->get('/admin')->assertOk();
        $this->get(MovieResource::getUrl('index'))->assertOk();
        $this->get(PaymentTransactionResource::getUrl('index'))->assertForbidden();
    }

    public function test_movie_manager_can_manage_regular_profiles_but_not_admin_or_sensitive_user_fields(): void
    {
        $manager = $this->userForRole('movie_manager');
        $customer = $this->userForRole('customer');
        $administrator = $this->userForRole('admin');
        $this->actingAs($manager);

        $this->assertTrue(UserResource::canViewAny());
        $this->assertTrue(UserResource::canEdit($customer));
        $this->assertFalse(UserResource::canEdit($administrator));
        $this->assertFalse(UserResource::canCreate());
        $this->assertFalse(UserResource::canDelete($customer));
        $this->assertFalse(UserResource::canManageRoles());
        $this->assertFalse(UserResource::canManageSubscriptions());
        $this->assertFalse(UserResource::canManageUserSecurity());
        $this->assertFalse(UserResource::canSuspendOrBan($customer));
    }

    public function test_existing_administrator_remains_an_unconditional_superuser(): void
    {
        $administrator = $this->userForRole('admin');
        $administrator->role->permissions()->detach();
        $administrator->unsetRelation('role');
        $this->actingAs($administrator);

        $this->assertTrue($administrator->canAccessPanel(Filament::getPanel('admin')));
        $this->assertTrue(RoleResource::canViewAny());
        $this->assertTrue(PaymentTransactionResource::canViewAny());
        $this->assertTrue(RevenueStatsWidget::canView());
        $this->assertTrue(FinancialSettingsPage::canAccess());
        $this->assertTrue(UserResource::canManageRoles());
        $this->assertTrue(UserResource::canManageSubscriptions());
        $this->assertTrue(UserResource::canManageUserSecurity());
        $this->get(RoleResource::getUrl('index'))->assertOk();
        $this->get(RoleResource::getUrl('create'))->assertOk();
    }

    public function test_admin_can_create_a_custom_role_from_seeded_permissions(): void
    {
        $role = Role::query()->create([
            'name' => 'catalog_viewer',
            'display_name' => 'Catalog Viewer',
            'description' => 'Read-only movie catalog access',
        ]);
        $role->permissions()->attach(Permission::query()->whereIn('name', [
            AdminPermissionRegistry::ACCESS_ADMIN,
            AdminPermissionRegistry::resourcePermission(MovieResource::class, 'view'),
        ])->pluck('id'));

        $viewer = User::factory()->create(['role_id' => $role->id]);
        $this->actingAs($viewer);

        $this->assertTrue($viewer->canAccessPanel(Filament::getPanel('admin')));
        $this->assertTrue(MovieResource::canViewAny());
        $this->assertFalse(MovieResource::canCreate());
        $this->assertFalse(MovieResource::canEdit(new Movie));
        $this->assertFalse(PaymentTransactionResource::canViewAny());
    }

    public function test_customer_and_creator_roles_keep_their_existing_non_admin_behavior(): void
    {
        $customer = $this->userForRole('customer');
        $vj = $this->userForRole('vj');
        $mediaLibrary = $this->userForRole('media_library');

        $this->assertFalse($customer->canAccessPanel(Filament::getPanel('admin')));
        $this->assertFalse($vj->canAccessPanel(Filament::getPanel('admin')));
        $this->assertFalse($mediaLibrary->canAccessPanel(Filament::getPanel('admin')));
        $this->assertTrue($vj->isVJ());
        $this->assertTrue($mediaLibrary->isMediaLibrary());
        $this->assertFalse(Gate::forUser($customer)->allows('viewAny', Movie::class));
        $this->assertTrue(Gate::forUser($vj)->allows('viewAny', Movie::class));
        $this->assertTrue(Gate::forUser($mediaLibrary)->allows('viewAny', Movie::class));
    }

    public function test_permission_seeder_is_complete_idempotent_and_preserves_added_grants(): void
    {
        $permissionCount = Permission::query()->count();
        $extraPermission = Permission::query()->where('name', AdminPermissionRegistry::OPERATE_SYSTEM)->firstOrFail();
        $movieManager = Role::query()->where('name', 'movie_manager')->firstOrFail();
        $movieManager->permissions()->syncWithoutDetaching([$extraPermission->id]);

        $this->seed(RolePermissionSeeder::class);

        $this->assertSame($permissionCount, Permission::query()->count());
        $this->assertTrue($movieManager->fresh()->permissions->contains('name', AdminPermissionRegistry::OPERATE_SYSTEM));

        foreach (AdminPermissionRegistry::resourceClasses() as $resourceClass) {
            foreach (['view', 'create', 'update', 'delete'] as $action) {
                $this->assertDatabaseHas('permissions', [
                    'name' => AdminPermissionRegistry::resourcePermission($resourceClass, $action),
                ]);
            }
        }
    }

    private function userForRole(string $roleName): User
    {
        return User::factory()->create([
            'role_id' => Role::query()->where('name', $roleName)->firstOrFail()->id,
        ]);
    }
}
