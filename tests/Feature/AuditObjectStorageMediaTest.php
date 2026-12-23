<?php

namespace Tests\Feature;

use App\Jobs\FetchVideoFromUrlJob;
use App\Models\Movie;
use App\Models\VideoSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AuditObjectStorageMediaTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_quarantines_and_requeues_a_truncated_object_from_the_retained_original(): void
    {
        Queue::fake();
        Storage::fake('r2');
        $this->configureR2();

        $movie = Movie::factory()->create();
        $key = 'videos/movies/'.$movie->id.'/truncated.mp4';
        Storage::disk('r2')->put($key, str_repeat('x', 138688));

        $source = VideoSource::create([
            'sourceable_type' => Movie::class,
            'sourceable_id' => $movie->id,
            'type' => 'contabo_object_storage',
            'url' => 'https://media.invalid/'.$key,
            'file_path' => 'https://media.invalid/'.$key,
            'quality' => '720p',
            'format' => 'mp4',
            'file_size' => 490228701,
            'is_primary' => true,
            'is_active' => true,
            'storage_target_key' => 'r2_nbx',
            'metadata' => [
                'public_url' => 'https://media.invalid/'.$key,
                'source_url' => 'https://origin.invalid/rob-peace.mp4',
            ],
        ]);

        $this->artisan('media:audit-object-sources', [
            '--source' => [$source->id],
            '--repair' => true,
        ])->assertSuccessful();

        $source->refresh();
        $this->assertFalse($source->is_active);
        $this->assertTrue($source->is_primary);
        $this->assertSame('invalid', $source->health_status);
        $this->assertSame('queued', $source->metadata['fetch_status']);
        $this->assertSame('queued', $source->metadata['repair']['status']);
        Storage::disk('r2')->assertExists($key);

        Queue::assertPushed(FetchVideoFromUrlJob::class, function (FetchVideoFromUrlJob $job) use ($source): bool {
            return $job->videoSourceId === $source->id
                && $job->url === 'https://origin.invalid/rob-peace.mp4'
                && $job->storageTargetKey === 'r2_nbx';
        });
    }

    public function test_repair_mode_does_not_deactivate_an_invalid_source_without_an_original_url(): void
    {
        Queue::fake();
        Storage::fake('r2');
        $this->configureR2();

        $movie = Movie::factory()->create();
        $key = 'videos/movies/'.$movie->id.'/truncated.mp4';
        Storage::disk('r2')->put($key, str_repeat('x', 138688));
        $url = 'https://media.invalid/'.$key;
        $source = VideoSource::create([
            'sourceable_type' => Movie::class,
            'sourceable_id' => $movie->id,
            'type' => 'contabo_object_storage',
            'url' => $url,
            'file_path' => $url,
            'quality' => '720p',
            'format' => 'mp4',
            'is_primary' => true,
            'is_active' => true,
            'storage_target_key' => 'r2_nbx',
            'metadata' => ['public_url' => $url],
        ]);

        $this->artisan('media:audit-object-sources', [
            '--source' => [$source->id],
            '--repair' => true,
        ])->assertSuccessful();

        $this->assertTrue($source->fresh()->is_active);
        Queue::assertNothingPushed();
    }

    private function configureR2(): void
    {
        config([
            'cache.default' => 'array',
            'services.contabo_object_storage.min_fetch_bytes' => 262144,
            'services.contabo_object_storage.validate_media' => false,
            'filesystems.disks.r2.key' => 'test-key',
            'filesystems.disks.r2.secret' => 'test-secret',
            'filesystems.disks.r2.bucket' => 'test-bucket',
            'filesystems.disks.r2.endpoint' => 'https://r2.invalid',
            'storage_targets.targets.r2_nbx.enabled' => true,
            'storage_targets.targets.r2_nbx.disk' => 'r2',
            'storage_targets.targets.r2_nbx.bucket' => 'test-bucket',
            'storage_targets.targets.r2_nbx.endpoint' => 'https://r2.invalid',
            'storage_targets.targets.r2_nbx.public_url' => 'https://media.invalid',
        ]);
    }
}
