<?php

namespace Tests\Feature\Storage;

use App\Services\Storage\LaravelAssetObjectStorageService;
use App\Services\Storage\StorageTargetRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LaravelAssetObjectStorageServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_and_private_aliases_are_bound_to_the_selected_object_target_not_a_local_root(): void
    {
        config([
            'storage_migration.default_public_target_key' => 'asset_test',
            'storage_migration.default_private_target_key' => 'asset_test',
            'storage_targets.targets.asset_test' => [
                'label' => 'Asset test storage',
                'provider' => 's3_compatible',
                'disk' => 'asset_test',
                'endpoint' => 'https://objects.example.test',
                'region' => 'auto',
                'bucket' => 'assets',
                'public_url' => 'https://cdn.example.test',
                'enabled' => true,
                'writable' => true,
            ],
            'filesystems.disks.asset_test' => [
                'driver' => 's3',
                'key' => 'test-key',
                'secret' => 'test-secret',
                'region' => 'auto',
                'bucket' => 'assets',
                'endpoint' => 'https://objects.example.test',
                'use_path_style_endpoint' => true,
            ],
        ]);
        $this->app->forgetInstance(StorageTargetRegistry::class);

        app(LaravelAssetObjectStorageService::class)->configureApplicationDisks();

        $this->assertSame('s3', config('filesystems.disks.public.driver'));
        $this->assertSame('s3', config('filesystems.disks.private.driver'));
        $this->assertSame('assets', config('filesystems.disks.public.bucket'));
        $this->assertArrayNotHasKey('root', config('filesystems.disks.public'));
        $this->assertArrayNotHasKey('root', config('filesystems.disks.private'));
        $this->assertSame('local', config('livewire.temporary_file_upload.disk'));
    }
}
