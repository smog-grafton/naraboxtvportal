<?php

namespace Tests\Feature\Storage;

use App\Jobs\MigrateLaravelAsset;
use App\Models\ManagedStorageTarget;
use App\Models\StorageMigrationItem;
use App\Services\Storage\LaravelAssetMigrationService;
use App\Services\Storage\LaravelAssetUrlResolver;
use App\Services\Storage\StorageTargetRegistry;
use App\Services\TmdbService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LaravelAssetMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('legacy_public');
        Storage::fake('asset_test');
        config([
            'storage_migration.queue_enabled' => true,
            'storage_migration.source_disk' => 'public',
            'storage_migration.default_public_target_key' => 'asset_test',
            'storage_migration.default_private_target_key' => 'asset_test',
            'storage_targets.targets.asset_test' => [
                'label' => 'Test object storage',
                'provider' => 's3_compatible',
                'disk' => 'asset_test',
                'endpoint' => 'https://objects.example.test',
                'region' => 'auto',
                'bucket' => 'assets',
                'public_url' => 'https://cdn.example.test',
                'path_prefix' => 'assets',
                'enabled' => true,
                'writable' => true,
                'capacity_bytes' => 10_000_000,
            ],
            'filesystems.disks.asset_test.key' => 'test-key',
            'filesystems.disks.asset_test.secret' => 'test-secret',
            'filesystems.disks.asset_test.bucket' => 'assets',
            'filesystems.disks.asset_test.endpoint' => 'https://objects.example.test',
        ]);
        $this->app->forgetInstance(StorageTargetRegistry::class);
    }

    public function test_scan_records_eligible_assets_and_skips_nbx_video_files(): void
    {
        Storage::disk('public')->put('tmdb/posters/poster.jpg', 'poster');
        Storage::disk('public')->put('videos/legacy.mp4', 'video');

        $run = app(LaravelAssetMigrationService::class)->scan(dryRun: true);

        $this->assertSame('dry_run', $run->status);
        $this->assertSame(2, $run->total_files);
        $this->assertSame(1, $run->eligible_files);
        $this->assertSame(1, $run->skipped_files);
        $this->assertDatabaseHas('storage_migration_items', [
            'source_path' => 'videos/legacy.mp4',
            'status' => StorageMigrationItem::SKIPPED,
        ]);
    }

    public function test_verified_upload_keeps_the_local_source_by_default(): void
    {
        Storage::disk('public')->put('tmdb/posters/poster.jpg', 'poster');
        $service = app(LaravelAssetMigrationService::class);
        $run = $service->scan(dryRun: false);
        $item = $run->items()->where('source_path', 'tmdb/posters/poster.jpg')->firstOrFail();

        $service->migrate($item);

        $item->refresh();
        $run = $service->refreshRun($run);
        Storage::disk('asset_test')->assertExists('tmdb/posters/poster.jpg');
        Storage::disk('public')->assertExists('tmdb/posters/poster.jpg');
        $this->assertSame(StorageMigrationItem::VERIFIED, $item->status);
        $this->assertSame('verified', $item->verification_status);
        $this->assertSame(1, $run->successful_files);
    }

    public function test_small_reviewed_run_can_move_now_without_queuing_a_job(): void
    {
        Queue::fake();
        Storage::disk('public')->put('tmdb/posters/poster.jpg', 'poster');
        $service = app(LaravelAssetMigrationService::class);
        $run = $service->scan(dryRun: false);

        $run = $service->migrateNow($run);

        Storage::disk('asset_test')->assertExists('tmdb/posters/poster.jpg');
        Storage::disk('public')->assertExists('tmdb/posters/poster.jpg');
        Queue::assertNothingPushed();
        $this->assertSame('completed', $run->status);
        $this->assertSame(1, $run->successful_files);
    }

    public function test_queued_run_moves_each_claimed_item_once(): void
    {
        Queue::fake();
        Storage::disk('public')->put('tmdb/posters/one.jpg', 'one');
        Storage::disk('public')->put('tmdb/posters/two.jpg', 'two');
        $service = app(LaravelAssetMigrationService::class);
        $run = $service->scan(dryRun: false);

        $service->queue($run);
        $service->migrateQueuedItem($run->items()->firstOrFail()->id);
        $run = $run->fresh();

        $this->assertSame('running', $run->status);
        $this->assertSame(1, $run->successful_files);
        $this->assertSame(1, $run->items()->where('status', StorageMigrationItem::QUEUED)->count());
        Queue::assertPushed(MigrateLaravelAsset::class, 2);

        $moved = $run->items()->where('status', StorageMigrationItem::VERIFIED)->firstOrFail();
        (new MigrateLaravelAsset($moved->id))->handle($service);
        $this->assertSame(1, $moved->fresh()->attempts);
    }

    public function test_move_now_applies_the_size_guard_to_only_the_requested_batch(): void
    {
        Queue::fake();
        config(['storage_migration.direct_max_bytes' => 5]);
        Storage::disk('public')->put('tmdb/posters/first.jpg', 'tiny');
        Storage::disk('public')->put('tmdb/posters/later.jpg', 'too-large');

        $service = app(LaravelAssetMigrationService::class);
        $run = $service->scan(dryRun: false);

        $run = $service->migrateNow($run, 1);

        Storage::disk('asset_test')->assertExists('tmdb/posters/first.jpg');
        Storage::disk('asset_test')->assertMissing('tmdb/posters/later.jpg');
        $this->assertSame(1, $run->successful_files);
        $this->assertSame(1, $run->items()->where('status', StorageMigrationItem::PENDING)->count());
        Queue::assertNothingPushed();
    }

    public function test_resolver_uses_verified_destination_without_touching_external_urls(): void
    {
        StorageMigrationItem::query()->create([
            'source_disk' => 'public',
            'destination_target_key' => 'asset_test',
            'destination_disk' => 'asset_test',
            'category' => 'tmdb',
            'visibility' => 'public',
            'source_path' => 'tmdb/posters/migrated.jpg',
            'destination_path' => 'tmdb/posters/migrated.jpg',
            'file_size' => 6,
            'status' => StorageMigrationItem::VERIFIED,
            'verification_status' => 'verified',
        ]);
        Storage::disk('asset_test')->put('tmdb/posters/migrated.jpg', 'poster');
        config(['storage_migration.resolver_enabled' => true]);

        $resolved = app(LaravelAssetUrlResolver::class)->publicUrl('tmdb/posters/migrated.jpg');

        $this->assertSame('https://cdn.example.test/tmdb/posters/migrated.jpg', $resolved);
        $this->assertSame('https://image.tmdb.org/t/p/w500/poster.jpg', app(LaravelAssetUrlResolver::class)->publicUrl('https://image.tmdb.org/t/p/w500/poster.jpg'));
    }

    public function test_resolver_keeps_copied_legacy_assets_local_when_public_is_an_object_alias(): void
    {
        config([
            'app.url' => 'https://portal.example.test',
            // Reproduce the accidental VPS configuration: `public` is no
            // longer local, but copied images still live on legacy_public.
            'storage_migration.source_disk' => 'public',
            'storage_migration.legacy_disk' => 'legacy_public',
            'storage_migration.resolver_enabled' => false,
        ]);
        Storage::disk('legacy_public')->put('actors/legacy.jpg', 'legacy-image');
        $resolver = app(LaravelAssetUrlResolver::class);
        $expected = url('/storage/actors/legacy.jpg');

        $this->assertSame($expected, $resolver->publicUrl('actors/legacy.jpg'));
        $this->assertSame($expected, $resolver->publicUrl('storage/actors/legacy.jpg'));
        $this->assertSame($expected, $resolver->publicUrl('/storage/actors/legacy.jpg'));
        $this->assertSame($expected, $resolver->publicUrl('storage/storage/actors/legacy.jpg'));
    }

    public function test_resolver_keeps_existing_absolute_portal_urls_unchanged(): void
    {
        $url = 'https://portal.naraboxtv.com/storage/actors/legacy.jpg';

        $this->assertSame($url, app(LaravelAssetUrlResolver::class)->publicUrl($url));
    }

    public function test_new_tmdb_downloads_use_the_configured_logical_storage_target(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLkzgAAAABJRU5ErkJggg==');
        Http::fake(['https://image.tmdb.org/*' => Http::response($png, 200)]);
        $stored = app(TmdbService::class)->downloadImage('/unit.png', 'w500', 'poster');
        $path = 'tmdb/posters/tmdb_'.md5('/unit.pngw500').'.png';

        $this->assertNotNull($stored);
        Storage::disk('asset_test')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
        $this->assertSame('https://cdn.example.test/'.$path, $stored);
    }

    public function test_a_managed_target_registers_without_a_filesystem_config_deployment(): void
    {
        $record = ManagedStorageTarget::query()->create([
            'key' => 'future_r2',
            'label' => 'Future R2 archive',
            'provider' => 'cloudflare_r2',
            'endpoint' => 'https://account.r2.cloudflarestorage.com',
            'region' => 'auto',
            'bucket' => 'archive',
            'public_url' => 'https://archive.example.test',
            'path_prefix' => 'media',
            'access_key' => 'test-key',
            'secret_key' => 'test-secret',
            'enabled' => true,
            'writable' => true,
        ]);
        $this->app->forgetInstance(StorageTargetRegistry::class);

        $target = app(StorageTargetRegistry::class)->findOrFail($record->key);
        Storage::fake($target->disk);

        Storage::disk('public')->put('tmdb/posters/future.jpg', 'poster');
        $run = app(LaravelAssetMigrationService::class)->scan(
            dryRun: false,
            publicTargetKey: $record->key,
            privateTargetKey: $record->key,
        );
        $item = $run->items()->where('source_path', 'tmdb/posters/future.jpg')->firstOrFail();
        app(LaravelAssetMigrationService::class)->migrate($item);

        Storage::disk($target->disk)->assertExists('tmdb/posters/future.jpg');
        $this->assertSame($record->key, $item->fresh()->destination_target_key);
    }
}
