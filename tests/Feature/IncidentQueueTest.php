<?php

namespace Tests\Feature;

use App\Jobs\MigrateLaravelAsset;
use App\Jobs\ReconcilePaymentTransaction;
use App\Jobs\SendCampaignJob;
use App\Jobs\SendTemplatedEmailJob;
use App\Listeners\SendPaymentCommunications;
use App\Listeners\SendWelcomeCommunication;
use App\Models\StorageMigrationItem;
use App\Services\QueueRuntimeService;
use App\Services\Storage\LaravelAssetMigrationService;
use App\Services\Storage\StorageTargetRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class IncidentQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_campaigns_and_heavy_jobs_are_isolated_from_transactional_work(): void
    {
        config(['queue.priorities.connections.payments' => 'redis', 'queue.priorities.connections.communications' => 'redis']);
        $payment = new ReconcilePaymentTransaction(1);
        $reset = new SendTemplatedEmailJob('user@example.test', 'password_reset');
        $campaign = new SendTemplatedEmailJob('user@example.test', 'news', campaignId: 1);
        $this->assertSame('redis', $payment->connection);
        $this->assertSame('critical-payments', $payment->queue);
        $this->assertSame('communications', $reset->queue);
        $this->assertSame('redis', $reset->connection);
        $this->assertSame('campaigns', $campaign->queue);
        $this->assertSame('campaigns', (new SendCampaignJob(1))->queue);
        $this->assertSame('asset-migration', (new MigrateLaravelAsset(1))->queue);
        $this->assertSame('communications', (new SendWelcomeCommunication)->viaQueue());
        $this->assertSame('communications', (new SendPaymentCommunications)->viaQueue());
    }

    public function test_repeated_scheduler_dispatch_keeps_only_one_payment_check(): void
    {
        config(['queue.priorities.connections.payments' => 'database', 'queue.connections.database.after_commit' => false]);
        ReconcilePaymentTransaction::dispatch(987654);
        ReconcilePaymentTransaction::dispatch(987654);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'critical-payments')->count());
    }

    public function test_scanning_does_not_dispatch_and_reviewed_migration_is_bounded_and_claimed(): void
    {
        Queue::fake();
        Storage::fake('legacy_public');
        Storage::fake('incident_target');
        config([
            'storage_migration.source_disk' => 'legacy_public',
            'storage_migration.queue_enabled' => true,
            'storage_migration.batch_size' => 2,
            'storage_migration.default_public_target_key' => 'incident_target',
            'storage_targets.targets.incident_target' => ['disk' => 'incident_target', 'enabled' => true, 'writable' => true, 'provider' => 's3_compatible', 'bucket' => 'test', 'endpoint' => 'https://objects.example.test'],
            'filesystems.disks.incident_target.key' => 'test', 'filesystems.disks.incident_target.secret' => 'test',
            'filesystems.disks.incident_target.bucket' => 'test', 'filesystems.disks.incident_target.endpoint' => 'https://objects.example.test',
        ]);
        $this->app->forgetInstance(StorageTargetRegistry::class);
        for ($i = 0; $i < 5; $i++) Storage::disk('legacy_public')->put('tmdb/posters/'.$i.'.jpg', 'test');
        $service = app(LaravelAssetMigrationService::class);
        $run = $service->scan();
        Queue::assertNothingPushed();
        $service->queue($run);
        Queue::assertPushed(MigrateLaravelAsset::class, 2);
        $item = $run->items()->where('status', StorageMigrationItem::QUEUED)->firstOrFail();
        $this->assertFalse($service->queueItem($item));
        Queue::assertPushed(MigrateLaravelAsset::class, 2);
        $service->scan();
        $this->assertSame(StorageMigrationItem::QUEUED, $item->fresh()->status);
        $this->assertSame($run->id, $item->fresh()->storage_migration_run_id);
        config(['storage_migration.queue_enabled' => false]);
        $this->expectException(\RuntimeException::class);
        $service->queue($run);
    }

    public function test_runtime_counts_delayed_separately_and_legacy_reroute_preserves_jobs(): void
    {
        foreach ([[null, time() - 1], [time(), time() - 1], [null, time() + 600]] as [$reserved, $available]) {
            DB::table('jobs')->insert(['queue' => 'default', 'payload' => json_encode(['displayName' => MigrateLaravelAsset::class]), 'attempts' => 0, 'reserved_at' => $reserved, 'available_at' => $available, 'created_at' => time() - 3600]);
        }
        $stats = app(QueueRuntimeService::class)->snapshot('database', 'default');
        $this->assertSame(1, $stats['ready']);
        $this->assertSame(1, $stats['reserved']);
        $this->assertSame(1, $stats['delayed']);
        $this->artisan('queue:reroute-legacy', ['--class' => MigrateLaravelAsset::class])->assertSuccessful();
        $this->assertSame(3, DB::table('jobs')->where('queue', 'default')->count());
        $this->artisan('queue:reroute-legacy', ['--class' => MigrateLaravelAsset::class, '--apply' => true])->assertSuccessful();
        $this->assertSame(3, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('jobs')->where('queue', 'default')->count());
        $this->assertSame(2, DB::table('jobs')->where('queue', 'asset-migration')->count());
    }
}
