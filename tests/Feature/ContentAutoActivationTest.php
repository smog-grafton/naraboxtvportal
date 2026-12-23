<?php

namespace Tests\Feature;

use App\Events\EpisodePublished;
use App\Events\MoviePublished;
use App\Events\ShowPublished;
use App\Models\Movie;
use App\Models\TVShow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ContentAutoActivationTest extends TestCase
{
    use RefreshDatabase;

    private const WAITING = ['is_active' => false, 'publication_status' => 'awaiting_source',
        'editorial_status' => 'approved', 'submission_origin' => 'administrator'];

    private const SOURCE = ['url' => 'https://example.test/film.mp4', 'type' => 'url',
        'is_active' => true, 'health_status' => 'healthy'];

    public function test_only_verified_active_sources_publish_once(): void
    {
        Event::fake([MoviePublished::class]);
        $movie = Movie::factory()->create(self::WAITING);
        $source = $movie->videoSources()->create(self::SOURCE);
        $this->assertFalse($movie->fresh()->is_active);
        $source->update(['verified_at' => now(), 'health_status' => 'invalid']);
        $this->assertFalse($movie->fresh()->is_active);
        $source->update(['health_status' => 'healthy']);
        $published = $movie->fresh()->published_at;
        $this->assertNotNull($published);
        $source->update(['metadata' => ['callback' => 2]]);
        $this->assertTrue($published->eq($movie->fresh()->published_at));
        Event::assertDispatchedTimes(MoviePublished::class, 1);
    }

    public function test_missing_nbx_job_preserves_playback_and_automatic_polling_skips_it(): void
    {
        config(['services.nbx_engine.base_url' => 'https://engine.example.test']);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response([], 404)]);
        $movie = Movie::factory()->create();
        $source = $movie->videoSources()->create(['type' => 'nbx-engine', 'processing_job_id' => 'missing-job',
            'url' => 'https://example.test/film.mp4', 'is_active' => true]);
        $result = app(\App\Services\NbxVideoSourceService::class)->sync($source);
        $this->assertSame('remote_missing', $result->metadata['nbx_sync_status']);
        $this->assertSame('NBX_REMOTE_MISSING', $result->metadata['nbx_sync_error_code']);
        $this->assertTrue($result->is_active);
        $this->assertSame($source->url, $result->url);
        $requests = \Illuminate\Support\Facades\Http::recorded()->count();
        $this->artisan('nbx:sync-video-sources')->assertSuccessful();
        \Illuminate\Support\Facades\Http::assertSentCount($requests);
    }

    public function test_rate_limit_stops_the_entire_poll_without_an_http_retry(): void
    {
        config(['services.nbx_engine.base_url' => 'https://engine.example.test']);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response([], 429)]);
        $movie = Movie::factory()->create();
        foreach (['first', 'second'] as $job) {
            $movie->videoSources()->create(['type' => 'nbx-engine', 'processing_job_id' => $job]);
        }
        $this->artisan('nbx:sync-video-sources')->assertFailed();
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_cdn_hints_and_disabled_sources_cannot_trigger_publication(): void
    {
        $movie = Movie::factory()->create(self::WAITING);
        $source = $movie->videoSources()->create(self::SOURCE + ['metadata' => ['cdn_ready' => true]]);
        $this->assertFalse($movie->fresh()->is_active);
        $source->update(['verified_at' => now(), 'metadata' => ['requested_active' => false]]);
        $this->assertFalse($movie->fresh()->is_active);
    }

    public function test_targeted_reconciliation_requires_apply_and_preserves_ambiguous_history(): void
    {
        Event::fake([MoviePublished::class]);
        $movie = Movie::factory()->create(self::WAITING);
        $legacy = Movie::factory()->create(['publication_status' => 'draft'] + self::WAITING);
        foreach ([$movie, $legacy] as $owner) {
            \App\Models\VideoSource::withoutEvents(fn () => $owner->videoSources()->create(self::SOURCE + ['verified_at' => now()]));
        }
        $this->artisan('content:reconcile-activation', ['--movie' => $movie->id])->assertSuccessful();
        $this->assertFalse($movie->fresh()->is_active);
        $this->artisan('content:reconcile-activation', ['--movie' => $movie->id, '--apply' => true])->assertSuccessful();
        $this->assertTrue($movie->fresh()->is_active);
        $this->artisan('content:reconcile-activation', ['--movie' => $legacy->id, '--apply' => true])->assertSuccessful();
        $this->assertFalse($legacy->fresh()->is_active);
        Event::assertDispatchedTimes(MoviePublished::class, 1);
    }

    public function test_held_and_creator_records_stay_inactive(): void
    {
        Event::fake([MoviePublished::class]);
        foreach ([['publication_status' => 'draft'], ['content_status' => 'dmca_removed'],
            ['submission_origin' => 'creator', 'editorial_status' => 'submitted_for_review'],
            ['submission_origin' => 'creator', 'publication_status' => 'draft'],
            ['editorial_status' => 'suspended']] as $override) {
            $movie = Movie::factory()->create($override + self::WAITING);
            $movie->videoSources()->create(self::SOURCE + ['verified_at' => now()]);
            $this->assertFalse($movie->fresh()->is_active);
        }
        Event::assertNotDispatched(MoviePublished::class);
    }

    public function test_first_playable_episode_publishes_show_and_later_episodes_publish_individually(): void
    {
        Event::fake([EpisodePublished::class, ShowPublished::class]);
        $show = TVShow::factory()->create(self::WAITING);
        $season = $show->seasons()->create(['number' => 1, 'media_id' => Movie::factory()->create()->id]);
        foreach ([1, 2] as $number) {
            $episode = $season->episodes()->create(self::WAITING + ['title' => "Part $number", 'number' => $number]);
            $episode->videoSources()->create(self::SOURCE + ['verified_at' => now()]);
            $this->assertTrue($episode->fresh()->is_active);
            $this->assertTrue($show->fresh()->is_active);
        }
        Event::assertDispatchedTimes(ShowPublished::class, 1);
        Event::assertDispatchedTimes(EpisodePublished::class, 2);
        $show->fresh()->update(['is_active' => false]);
        $episode = $season->episodes()->create(self::WAITING + ['title' => 'Held', 'number' => 3]);
        $episode->videoSources()->create(self::SOURCE + ['verified_at' => now()]);
        $this->assertFalse($episode->fresh()->is_active);
    }
}
