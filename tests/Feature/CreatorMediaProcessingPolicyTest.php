<?php

namespace Tests\Feature;

use App\Models\CreatorApplication;
use App\Models\CreatorContentSubmission;
use App\Models\CreatorPermission;
use App\Models\FinancialSetting;
use App\Models\Movie;
use App\Models\User;
use App\Models\VideoSource;
use App\Services\CreatorMediaProcessingPolicy;
use App\Services\TelescopeImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CreatorMediaProcessingPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_free_creator_defaults_to_the_compact_720p_teletyde_contract(): void
    {
        $policy = app(CreatorMediaProcessingPolicy::class);

        $this->assertSame('720p_compact', $policy->effectiveProcessing()['mode']);
        $this->assertSame(720, $policy->effectiveProcessing()['target_height']);
        $this->assertSame(26, $policy->effectiveProcessing()['rf']);
        $this->assertSame(30, $policy->effectiveProcessing()['max_frame_rate']);
        $this->assertTrue($policy->effectiveProcessing()['fast_start']);
        $this->assertFalse($policy->nbxPayload()['nbx_hls_720p']);
        $this->assertSame('optimized_only', $policy->nbxPayload()['nbx_retention_policy']);
    }

    public function test_unsafe_saved_defaults_are_clamped_until_the_admin_explicitly_enables_them(): void
    {
        FinancialSetting::create([
            'creator_share_bps' => 7000,
            'platform_share_bps' => 3000,
            'creator_upload_settings' => [
                'default_telescope_profile' => '1080p_balanced',
                'maximum_resolution' => 1080,
                'allow_1080p' => false,
                'allow_original_quality_ingest' => false,
            ],
        ]);

        $policy = app(CreatorMediaProcessingPolicy::class);
        $this->assertSame('720p_compact', $policy->effectiveProcessing()['mode']);
        $this->assertSame(720, $policy->effectiveProcessing()['target_height']);

        FinancialSetting::current()->update([
            'creator_upload_settings' => [
                'default_telescope_profile' => '1080p_balanced',
                'maximum_resolution' => 1080,
                'allow_1080p' => true,
                'default_rf' => 23,
            ],
        ]);

        $this->assertSame('1080p_balanced', app(CreatorMediaProcessingPolicy::class)->effectiveProcessing()['mode']);
    }

    public function test_creator_telegram_source_uses_telescope_and_cannot_override_compact_processing(): void
    {
        config()->set('services.telebot.base_url', 'https://teletyde.example');
        config()->set('services.telebot.api_token', 'worker-token');
        Http::fake([
            'https://teletyde.example/api/worker/telescope/jobs' => Http::response([
                'accepted' => true,
                'job_id' => 'creator-telescope-1',
                'status' => 'queued',
            ], 202),
        ]);

        $creator = $this->creator();
        $movie = Movie::factory()->create([
            'submitted_by' => $creator->id,
            'is_active' => false,
            'publish_status' => 'draft',
        ]);

        $this->withHeader(config('api.header', 'X-API-KEY'), (string) config('api.key'))
            ->actingAs($creator, 'sanctum')
            ->postJson("/api/v1/creator/movies/{$movie->id}/sources", [
                'type' => 'telegram',
                'url' => 'https://t.me/creator_source/42',
                // A stale or tampered browser must not be able to lift the cap.
                'processing_profile' => 'quality',
                'max_resolution' => 1080,
                'hls_1080p' => true,
                'retention_policy' => 'retain_original',
            ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'telescope');

        $source = VideoSource::query()->sole();
        $submission = CreatorContentSubmission::query()->sole();
        $this->assertSame('telescope', $source->type);
        $this->assertSame('720p_compact', data_get($source->metadata, 'processing.mode'));
        $this->assertSame(720, data_get($source->metadata, 'processing.target_height'));
        $this->assertSame(26, data_get($source->metadata, 'processing.rf'));
        $this->assertSame($creator->id, data_get($source->metadata, 'creator_user_id'));
        $this->assertSame($submission->id, data_get($source->metadata, 'creator_submission_id'));
        $this->assertSame('queued', $submission->processing_status);
        Http::assertSent(fn ($request) => $request->url() === 'https://teletyde.example/api/worker/telescope/jobs'
            && $request['processing']['mode'] === '720p_compact'
            && $request['processing']['target_height'] === 720
            && $request['metadata']['creator_max_source_bytes'] === 20 * 1024 * 1024 * 1024);
    }

    public function test_creator_cannot_start_a_second_active_job_until_the_first_finishes(): void
    {
        $creator = $this->creator();
        $activeMovie = Movie::factory()->create(['submitted_by' => $creator->id, 'is_active' => false]);
        $nextMovie = Movie::factory()->create(['submitted_by' => $creator->id, 'is_active' => false]);
        CreatorContentSubmission::create([
            'user_id' => $creator->id,
            'content_type' => Movie::class,
            'content_id' => $activeMovie->id,
            'submission_source' => 'telescope',
            'processing_status' => 'queued',
        ]);

        $this->expectException(ValidationException::class);

        app(CreatorMediaProcessingPolicy::class)->assertCanSubmit($creator, $nextMovie);
    }

    public function test_creator_can_retry_an_accepted_telescope_job_without_creating_another_source(): void
    {
        config()->set('services.telebot.base_url', 'https://teletyde.example');
        config()->set('services.telebot.api_token', 'worker-token');
        Http::fake([
            'https://teletyde.example/api/worker/telescope/jobs/creator-retry-job/retry' => Http::response([
                'accepted' => true,
                'job_id' => 'creator-retry-job',
                'status' => 'queued',
            ], 202),
        ]);

        $creator = $this->creator();
        $movie = Movie::factory()->create(['submitted_by' => $creator->id, 'is_active' => false]);
        $submission = CreatorContentSubmission::create([
            'user_id' => $creator->id,
            'content_type' => Movie::class,
            'content_id' => $movie->id,
            'submission_source' => 'telescope',
            'processing_status' => 'processing_failed',
            'result_metadata' => ['retryable' => true],
        ]);
        $source = $movie->videoSources()->create([
            'type' => 'telescope',
            'is_active' => false,
            'processing_job_id' => 'creator-retry-job',
            'metadata' => [
                'telescope_status' => 'failed',
                'creator_user_id' => $creator->id,
                'creator_submission_id' => $submission->id,
            ],
        ]);
        $submission->update(['video_source_id' => $source->id]);

        $this->withHeader(config('api.header', 'X-API-KEY'), (string) config('api.key'))
            ->actingAs($creator, 'sanctum')
            ->postJson("/api/v1/creator/submissions/{$submission->id}/retry")
            ->assertAccepted()
            ->assertJsonPath('message', 'Telescope retry accepted.');

        $this->assertSame('queued', $submission->fresh()->processing_status);
        $this->assertSame(1, $submission->fresh()->retry_count);
        $this->assertSame('queued', $source->fresh()->metadata['telescope_status']);
        $this->assertSame(1, VideoSource::query()->count());
        Http::assertSent(fn ($request) => $request->url() === 'https://teletyde.example/api/worker/telescope/jobs/creator-retry-job/retry');
    }

    public function test_telescope_completion_moves_the_matching_creator_submission_to_ready(): void
    {
        $creator = $this->creator();
        $movie = Movie::factory()->create(['submitted_by' => $creator->id, 'is_active' => false]);
        $submission = CreatorContentSubmission::create([
            'user_id' => $creator->id,
            'content_type' => Movie::class,
            'content_id' => $movie->id,
            'submission_source' => 'telescope',
            'processing_status' => 'processing',
        ]);
        $source = $movie->videoSources()->create([
            'type' => 'telescope',
            'is_active' => false,
            'processing_job_id' => 'creator-ready-job',
            'metadata' => [
                'telescope_status' => 'processing',
                'processing_contract_version' => 1,
                'requested_active' => true,
                'requested_primary' => true,
                'creator_user_id' => $creator->id,
                'creator_submission_id' => $submission->id,
                'processing' => ['mode' => '720p_compact'],
            ],
        ]);

        app(TelescopeImportService::class)->applyEvent($source, [
            'job_id' => 'creator-ready-job',
            'status' => 'ready',
            'progress' => 100,
            'storage' => [
                'storage_target' => 'r2_nbx',
                'bucket' => 'nbx',
                'object_key' => 'creator/ready.mp4',
                'public_url' => 'https://objects.example/creator/ready.mp4',
                'bytes' => 1_024,
            ],
            'processing_result' => [
                'method' => 'video_transcode',
                'source_size' => 2_048,
                'output_size' => 1_024,
                'validation' => ['passed' => true],
                'output_probe' => ['duration_seconds' => 90.2, 'video' => ['height' => 720]],
            ],
        ]);

        $this->assertSame('ready', $submission->fresh()->processing_status);
        $this->assertSame('Ready to publish', $submission->fresh()->processing_stage);
        $this->assertSame('ready', $movie->fresh()->processing_status);
        $this->assertTrue((bool) $source->fresh()->is_active);
    }

    private function creator(): User
    {
        $user = User::factory()->create();
        $application = CreatorApplication::create([
            'user_id' => $user->id,
            'creator_type' => 'vj',
            'application_mode' => 'create',
            'display_name' => $user->name,
            'status' => CreatorApplication::STATUS_DRAFT,
            'verification_status' => 'not_submitted',
        ]);

        CreatorPermission::create([
            'user_id' => $user->id,
            'creator_application_id' => $application->id,
            'draft_submission_enabled' => true,
        ]);

        return $user->fresh();
    }
}
