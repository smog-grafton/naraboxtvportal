<?php

namespace Tests\Feature\VjTemplates;

use App\Jobs\DispatchVideoSourceImport;
use App\Models\DownloadSource;
use App\Models\Movie;
use App\Models\VideoSource;
use App\Services\ContentCreation\VideoSourceProvisioner;
use App\Services\TelescopeImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class VideoSourceDispatchTest extends TestCase
{
    use QuickCreateFixtures;
    use RefreshDatabase;

    private function reserve(Movie $movie, string $link = 'https://t.me/c/2489865945/45', ?string $key = 'key-1'): VideoSource
    {
        return app(VideoSourceProvisioner::class)->reserve($movie, ['link' => $link], ['created_via' => 'test', 'submission_key' => $key]);
    }

    public function test_reservation_is_idempotent_per_submission_key(): void
    {
        Queue::fake();
        $movie = Movie::factory()->create();

        $first = $this->reserve($movie);
        $second = $this->reserve($movie);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, VideoSource::query()->count());
        Queue::assertPushed(DispatchVideoSourceImport::class, 1);
    }

    public function test_remote_url_without_an_explicit_mode_uses_direct_transfer_not_the_telegram_preset(): void
    {
        Queue::fake();
        \App\Support\Media\PublicHttpUrl::resolveHostsUsing(fn (string $host): array => ['93.184.216.34']);
        $movie = Movie::factory()->create();
        $provisioner = app(VideoSourceProvisioner::class);

        $default = $provisioner->reserve($movie, [
            'type' => 'telescope_remote_url',
            'link' => 'https://cdn.example.test/a.mp4',
        ], ['created_via' => 'test', 'submission_key' => 'remote-default']);
        $this->assertSame('direct_transfer', $default->metadata['processing']['mode']);

        $explicit = $provisioner->reserve($movie, [
            'type' => 'telescope_remote_url',
            'link' => 'https://cdn.example.test/b.mp4',
            'processing_mode' => '720p_compact',
        ], ['created_via' => 'test', 'submission_key' => 'remote-explicit']);
        $this->assertSame('720p_compact', $explicit->metadata['processing']['mode'], 'An explicit choice is still honoured.');
    }

    public function test_transient_failures_are_retried_then_reported_and_can_be_resubmitted_on_the_same_source(): void
    {
        $this->fakeTeletyde();
        Queue::fake();
        $movie = Movie::factory()->create();
        $source = $this->reserve($movie);
        $operationId = $source->metadata['dispatch']['operation_id'];
        $service = app(TelescopeImportService::class);

        // Http::fake() stubs are matched in order, so start a fresh fake.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            'https://teletyde.example/api/worker/telescope/jobs' => Http::response(['detail' => 'Telescope is disabled'], 503),
            'https://teletyde.example/*' => Http::response(['detail' => 'not found'], 404),
        ]);

        $result = $service->dispatchReserved($source->id, $operationId);
        $this->assertSame('transient', $result['outcome']);
        $this->assertSame('retrying', $source->fresh()->metadata['dispatch']['status']);

        $service->markDispatchFailed($source->id, $operationId, 'Teletyde unavailable at https://teletyde.example/api?token=abc');
        $failed = $source->fresh();
        $this->assertSame('failed', $failed->metadata['telescope_status']);
        $this->assertStringNotContainsString('https://', $failed->metadata['last_error'], 'URLs and tokens are redacted.');
        $this->assertFalse((bool) $failed->is_active);

        $newOperation = $service->requeueDispatch($failed);
        $this->assertNotSame($operationId, $newOperation);
        Queue::assertPushed(DispatchVideoSourceImport::class, fn ($job) => $job->operationId === $newOperation);

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['https://teletyde.example/api/worker/telescope/jobs' => Http::response(['accepted' => true, 'job_id' => 'job-42', 'status' => 'queued'], 202)]);
        $this->assertSame('dispatched', $service->dispatchReserved($source->id, $newOperation)['outcome']);
        $this->assertSame('job-42', $source->fresh()->processing_job_id);
        $this->assertSame(1, VideoSource::query()->count(), 'Retry reused the same source.');

        // A stale operation (the old one) can no longer dispatch.
        $this->assertSame('skipped', $service->dispatchReserved($source->id, $operationId)['outcome']);
    }

    public function test_rejected_submission_fails_immediately_without_retry(): void
    {
        $this->fakeTeletyde();
        Queue::fake();
        $movie = Movie::factory()->create();
        $source = $this->reserve($movie);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['https://teletyde.example/*' => Http::response(['detail' => 'Invalid Telegram link'], 422)]);

        (new DispatchVideoSourceImport($source->id, $source->metadata['dispatch']['operation_id']))
            ->handle(app(TelescopeImportService::class));

        $this->assertSame('failed', $source->fresh()->metadata['dispatch']['status']);
        $this->assertSame('failed', $source->fresh()->metadata['telescope_status']);
    }

    public function test_ambiguous_timeout_is_reconciled_by_looking_up_the_deterministic_job(): void
    {
        $this->fakeTeletyde();
        Queue::fake();
        $movie = Movie::factory()->create();
        $source = $this->reserve($movie);
        $operationId = $source->metadata['dispatch']['operation_id'];
        $service = app(TelescopeImportService::class);
        $expected = TelescopeImportService::expectedJobId($source);

        // First attempt: connection drops after Teletyde may have accepted it.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['https://teletyde.example/*' => fn () => throw new ConnectionException('timed out')]);
        $this->assertSame('transient', $service->dispatchReserved($source->id, $operationId)['outcome']);

        // Second attempt: the job exists, so it is adopted, not created again.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            'https://teletyde.example/api/worker/telescope/jobs/'.$expected => Http::response(['job_id' => $expected, 'status' => 'downloading', 'progress' => 12]),
            'https://teletyde.example/api/worker/telescope/jobs' => Http::response(['detail' => 'should not be called'], 500),
        ]);
        $this->assertSame('dispatched', $service->dispatchReserved($source->id, $operationId)['outcome']);
        $this->assertSame($expected, $source->fresh()->processing_job_id);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_edit_and_retry_refuses_a_processing_change_the_worker_cannot_apply(): void
    {
        $this->fakeTeletyde();
        $movie = Movie::factory()->create();
        $source = VideoSource::query()->create([
            'sourceable_type' => Movie::class, 'sourceable_id' => $movie->id, 'type' => 'telescope', 'quality' => '720p', 'format' => 'mp4',
            'is_active' => false, 'processing_job_id' => 'job-aspect',
            'metadata' => [
                'telescope_status' => 'failed', 'telescope_job_id' => 'job-aspect',
                'last_error' => 'Output display aspect ratio differs from the source.',
                'processing' => ['mode' => '720p_compact', 'ignore_dimensions' => false],
            ],
        ]);
        $service = app(TelescopeImportService::class);

        $this->assertTrue(TelescopeImportService::isDisplayAspectFailure($source));
        $this->assertFalse(TelescopeImportService::retryAcceptsProcessingChanges());

        try {
            $service->editAndRetry($source, ['ignore_dimensions' => true], null);
            $this->fail('A processing change must not be faked.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('cannot change processing options', $exception->getMessage());
        }
        Http::assertNothingSent();

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['https://teletyde.example/api/worker/telescope/jobs/job-aspect/retry' => Http::response(['job_id' => 'job-aspect', 'status' => 'queued', 'attempt' => 2])]);
        $retried = $service->editAndRetry($source, ['ignore_dimensions' => false], null);

        $this->assertSame('queued', $retried->metadata['telescope_status']);
        $log = $retried->metadata['attempt_log'];
        $this->assertSame('edit_retry', end($log)['kind']);
        $this->assertSame(2, end($log)['telescope_attempt']);
        $this->assertNotEmpty(end($log)['id']);
    }

    public function test_pending_import_never_deletes_other_download_links_and_replacements_remove_stale_links(): void
    {
        $movie = Movie::factory()->create(['download_enabled' => true]);
        $ready = VideoSource::query()->create([
            'sourceable_type' => Movie::class, 'sourceable_id' => $movie->id, 'type' => 'telescope', 'quality' => '720p', 'format' => 'mp4',
            'url' => 'https://cdn.example.test/ready.mp4', 'is_active' => true, 'metadata' => ['telescope_status' => 'ready'],
        ]);
        $this->assertSame(1, DownloadSource::query()->where('url', 'https://cdn.example.test/ready.mp4')->count());

        Queue::fake();
        $this->reserve($movie, key: 'pending-1');
        $this->assertSame(1, DownloadSource::query()->where('url', 'https://cdn.example.test/ready.mp4')->count(), 'A pending import owns no link and deletes none.');

        $ready->update(['url' => 'https://cdn.example.test/replacement.mp4']);
        $urls = DownloadSource::query()->where('downloadable_id', $movie->id)->pluck('url')->all();
        $this->assertSame(['https://cdn.example.test/replacement.mp4'], $urls, 'Exactly one link, never the stale one.');

        $ready->update(['is_active' => false]);
        $this->assertSame(0, DownloadSource::query()->where('downloadable_id', $movie->id)->count());
    }
}
