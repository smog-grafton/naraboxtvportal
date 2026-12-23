<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Storage\StorageTargetRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorageMigrationFilamentResourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_administrator_can_open_the_storage_migration_resource(): void
    {
        $role = Role::query()->create(['name' => 'admin', 'display_name' => 'Administrator']);
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user)
            ->get('/admin/storage-migration-items')
            ->assertOk()
            ->assertSee('Storage Migration')
            ->assertSee('Move files now')
            ->assertSee('Queue migration');
    }

    public function test_migration_target_options_are_the_same_registered_targets_used_by_video_sources(): void
    {
        $options = app(StorageTargetRegistry::class)->migrationSelectOptions();

        $this->assertArrayHasKey('contabo_nbx', $options);
        $this->assertArrayHasKey('contabo_nb_nbx', $options);
        $this->assertArrayHasKey('r2_nbx', $options);
        $this->assertStringContainsString('nb-nbx', $options['contabo_nb_nbx']);
    }
}
