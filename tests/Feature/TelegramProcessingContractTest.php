<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Services\Media\TelegramProcessingProfile;
use App\Services\TelescopeImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TelegramProcessingContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_profiles_match_the_worker_contract(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/telegram-processing-contract.json')), true);
        foreach ($fixture['examples'] as $row) {
            $this->assertSame($row['expected'], TelegramProcessingProfile::normalize($row['input']));
        }
    }

    public function test_raw_commands_and_unsafe_quality_are_rejected(): void
    {
        foreach ([['command' => 'echo unsafe'], ['rf' => 100], ['rf' => 23.5], ['encoder_preset' => ';bad'], ['audio_stream_index' => -1]] as $input) {
            try {
                TelegramProcessingProfile::normalize($input);
                $this->fail('Unsafe processing input accepted');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
    }

    public function test_submit_sends_structured_profile_and_defers_primary_activation(): void
    {
        config()->set('services.telebot.base_url', 'https://teletyde.example');
        config()->set('services.telebot.api_token', 'worker-token');
        Http::fake(['https://teletyde.example/*' => Http::response(['job_id' => 'job-1', 'accepted' => true], 202)]);
        $movie = Movie::factory()->create();
        $source = app(TelescopeImportService::class)->submit($movie, [
            'url' => 'https://t.me/demo/1', 'is_primary' => true, 'is_active' => true,
            'processing' => ['mode' => '720p_compact', 'rf' => 25, 'ignore_dimensions' => true],
        ], 'movie');
        $this->assertFalse((bool) $source->is_primary);
        $this->assertFalse((bool) $source->is_active);
        $this->assertSame(25, $source->metadata['processing']['rf']);
        $this->assertTrue($source->metadata['processing']['ignore_dimensions']);
        Http::assertSent(fn ($request) => $request['processing']['mode'] === '720p_compact'
            && $request['processing']['rf'] === 25
            && $request['processing']['ignore_dimensions'] === true
            && ! isset($request['command']));
    }

    private function source()
    {
        return Movie::factory()->create()->videoSources()->create([
            'type' => 'telescope', 'processing_job_id' => 'job-1', 'is_active' => false, 'is_primary' => false,
            'metadata' => ['telescope_status' => 'queued', 'processing_contract_version' => 1,
                'requested_active' => true, 'requested_primary' => true, 'telescope_attempt' => 1],
        ]);
    }

    private function ready($source): array
    {
        return ['job_id' => 'job-1', 'portal_source_id' => $source->id, 'attempt' => 1,
            'status' => 'ready', 'progress' => 100,
            'storage' => ['public_url' => 'https://cdn.example/movie.mp4', 'bytes' => 400,
                'storage_target' => 'r2_nbx', 'bucket' => 'nbx', 'object_key' => 'movie.mp4'],
            'processing_result' => ['method' => 'remux', 'profile' => 'auto', 'source_size' => 1000, 'output_size' => 400,
                'duration_seconds' => 2.5, 'validation' => ['passed' => true],
                'output_probe' => ['duration_seconds' => 123.4, 'video' => ['height' => 720]]],
        ];
    }

    public function test_validated_completion_stores_real_savings_and_media_duration(): void
    {
        $source = $this->source();
        $updated = app(TelescopeImportService::class)->applyEvent($source, $this->ready($source));
        $this->assertTrue((bool) $updated->is_active);
        $this->assertTrue((bool) $updated->is_primary);
        $this->assertSame(123, $updated->duration_seconds);
        $this->assertSame(600, $updated->metadata['metrics']['bytes_saved']);
        $this->assertEquals(60, $updated->metadata['metrics']['percentage_saved']);
    }

    public function test_unvalidated_completion_cannot_activate_source(): void
    {
        $source = $this->source();
        $event = $this->ready($source);
        unset($event['processing_result']);
        try {
            app(TelescopeImportService::class)->applyEvent($source, $event);
            $this->fail('Unvalidated completion accepted');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('validated final media', $exception->getMessage());
        }
        $this->assertFalse((bool) $source->fresh()->is_active);
    }

    public function test_old_attempt_callback_cannot_override_new_attempt(): void
    {
        $source = $this->source();
        $source->update(['metadata' => array_merge($source->metadata, ['telescope_attempt' => 2, 'telescope_status' => 'optimizing_video'])]);
        $updated = app(TelescopeImportService::class)->applyEvent($source, ['attempt' => 1, 'status' => 'failed', 'error' => 'old failure']);
        $this->assertSame('optimizing_video', $updated->metadata['telescope_status']);
    }

    public function test_callback_pending_cannot_activate_source(): void
    {
        $source = $this->source();
        $event = $this->ready($source);
        $event['status'] = 'callback_pending';
        $updated = app(TelescopeImportService::class)->applyEvent($source, $event);
        $this->assertFalse((bool) $updated->is_active);
        $this->assertNull($updated->url);
    }
}
