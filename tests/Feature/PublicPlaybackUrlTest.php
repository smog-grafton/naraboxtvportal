<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\SubscriptionPlan;
use App\Models\TVShow;
use App\Models\User;
use App\Models\UserPurchase;
use App\Models\UserRental;
use App\Models\UserSubscription;
use App\Models\VideoSource;
use App\Services\MediaSourceSelectionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicPlaybackUrlTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://usc1.contabostorage.com';

    private const PUBLIC_BASE = 'https://con-nbx.naraboxtv.com';

    private const REAL_PATH = '/5fa286e37e8b403abc5b60ba900a5c3d:nb-nbx/videos/nbx/6320bc8c-697c-4f56-8617-49adbf707abd/faststart/14_naraboxtv_com_play.mp4';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('media.contabo_public_proxy', [
            'enabled' => true,
            'origin_host' => 'usc1.contabostorage.com',
            'public_base_url' => self::PUBLIC_BASE,
        ]);
        Http::preventStrayRequests();
        $this->withHeader(config('api.header', 'X-API-KEY'), (string) config('api.key'));
    }

    #[DataProvider('sourceTypes')]
    public function test_movie_api_resolves_existing_source_without_mutating_storage(string $type, string $platform): void
    {
        $origin = self::ORIGIN.self::REAL_PATH;
        $public = self::PUBLIC_BASE.self::REAL_PATH;
        $movie = Movie::factory()->create(['is_free' => true, 'download_enabled' => false]);
        $source = $this->source($movie, $origin, ['type' => $type]);
        $storageFields = ['url', 'file_path', 'metadata', 'storage_disk', 'storage_bucket', 'storage_target_key', 'storage_object_key'];
        $stored = DB::table('video_sources')->where('id', $source->id)->first($storageFields);

        $response = $this->getJson("/api/v1/player/{$movie->id}?media_type=MOVIE&platform={$platform}")
            ->assertOk();
        foreach (['videoUrl', 'videoSources.0.url', 'preferred_source.url', 'source_candidates.0.url',
            'playback.url', 'playback.sources.0.url', 'playback.mp4_play_url', 'playback.mp4_url'] as $field) {
            $response->assertJsonPath($field, $public);
        }
        $this->getJson("/api/v1/movies/{$movie->id}")->assertOk()->assertJsonPath('videoUrl', $public);
        $this->assertSame((array) $stored, (array) DB::table('video_sources')->where('id', $source->id)->first($storageFields));
        $this->assertSame($origin, $source->fresh()->url);
        $this->assertSame($origin, app(MediaSourceSelectionService::class)->sourceUrl($source->fresh()));
        $this->assertSame($origin, app(MediaSourceSelectionService::class)->toCandidate($source->fresh())['url']);
        Http::assertNothingSent();
    }

    public static function sourceTypes(): array
    {
        return [
            ['contabo_object_storage', 'android'],
            ['nbx-engine', 'ios'],
            ['telescope', 'web'],
            ['tele_ob', 'android_tv'],
            ['url', 'web'],
        ];
    }

    public function test_mixed_quality_sources_and_metadata_use_public_urls_with_r2_unchanged(): void
    {
        $movie = Movie::factory()->create(['is_free' => true, 'download_enabled' => false]);
        $user = User::factory()->create(['plan' => 'monthly']);
        $nbx = self::ORIGIN.'/tenant:nbx/videos/480.mp4?x=%2F';
        $nbNbx = self::ORIGIN.'/tenant:nb-nbx/videos/720.mp4';
        $r2 = 'https://nbxgen.naraboxtv.com/videos/1080.mp4?x=%2f';
        $source = $this->source($movie, $nbx, [
            'type' => 'nbx-engine',
            'metadata' => [
                'provider' => 'nbx_engine',
                'mp4_play_url' => $nbx,
                'qualities' => [
                    ['id' => '480p', 'url' => $nbx],
                    ['id' => '720p', 'url' => $nbNbx],
                    ['id' => '1080p', 'url' => $r2],
                ],
            ],
        ]);
        $this->source($movie, $nbNbx, ['quality' => '720p', 'is_primary' => false]);
        $this->source($movie, $r2, ['quality' => '1080p', 'is_primary' => false]);
        $metadata = $source->metadata;
        $response = $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/player/{$movie->id}")->assertOk();
        $expected = [self::PUBLIC_BASE.'/tenant:nbx/videos/480.mp4?x=%2F', self::PUBLIC_BASE.'/tenant:nb-nbx/videos/720.mp4', $r2];
        foreach (['videoSources', 'source_candidates', 'playback.sources', 'playback.qualities'] as $field) {
            $this->assertEqualsCanonicalizing($expected, array_column($response->json($field), 'url'), $field);
        }
        $this->assertSame($metadata, $source->fresh()->metadata);
    }

    public function test_legacy_fallback_and_cached_movie_models_respect_kill_switch(): void
    {
        $origin = self::ORIGIN.'/tenant:nbx/legacy%20movie.mp4?x=1';
        $public = self::PUBLIC_BASE.'/tenant:nbx/legacy%20movie.mp4?x=1';
        $movie = Movie::factory()->create(['is_free' => true, 'video_url' => $origin, 'download_enabled' => false]);
        $cacheKey = 'movies_selected_today_'.app(\App\Services\CatalogVisibilityService::class)->cacheDimension().'_'.now()->toDateString();
        Cache::put($cacheKey, collect([$movie]), 3600);
        foreach ([true => $public, false => $origin] as $enabled => $expected) {
            config()->set('media.contabo_public_proxy.enabled', (bool) $enabled);
            $this->getJson("/api/v1/player/{$movie->id}")->assertOk()->assertJsonPath('videoUrl', $expected);
            $this->getJson('/api/v1/movies/selected-today')->assertOk()->assertJsonPath('data.0.videoUrl', $expected);
        }
        $this->assertSame($origin, Cache::get($cacheKey)->first()->video_url);
        $this->assertDatabaseHas('movies', ['id' => $movie->id, 'video_url' => $origin]);
    }

    public function test_hls_master_is_resolved_at_the_final_response_boundary(): void
    {
        $movie = Movie::factory()->create(['is_free' => true, 'download_enabled' => false]);
        $origin = self::ORIGIN.'/tenant:nbx/hls/master.m3u8?token=a%2Fb';
        $public = self::PUBLIC_BASE.'/tenant:nbx/hls/master.m3u8?token=a%2Fb';
        $source = $this->source($movie, $origin, [
            'type' => 'nbx-engine', 'format' => 'm3u8', 'quality' => 'auto',
            'media_role' => 'hls_master', 'health_status' => 'healthy', 'verified_at' => now(),
        ]);
        $this->getJson("/api/v1/player/{$movie->id}")->assertOk()
            ->assertJsonPath('videoUrl', $public)
            ->assertJsonPath('playback.hls_master_url', $public)
            ->assertJsonPath('playback.sources.0.url', $public);
        $this->assertSame($origin, $source->fresh()->url);
    }

    public function test_tv_episode_detail_and_player_use_the_same_mapping(): void
    {
        $show = TVShow::factory()->create(['is_free' => true]);
        $season = $show->seasons()->create(['number' => 1, 'title' => 'Season 1']);
        $episode = $season->episodes()->create(['number' => 1, 'title' => 'Episode 1', 'download_enabled' => false]);
        $origin = self::ORIGIN.'/tenant:nb-nbx/episode.mp4';
        $public = self::PUBLIC_BASE.'/tenant:nb-nbx/episode.mp4';
        $source = $this->source($episode, $origin);
        $this->getJson("/api/v1/tv-shows/{$show->id}")->assertOk()
            ->assertJsonPath('seasons.0.episodes.0.videoUrl', $public);
        $this->getJson("/api/v1/player/{$show->id}?media_type=TV_SHOW&episode={$episode->id}")->assertOk()
            ->assertJsonPath('videoUrl', $public)->assertJsonPath('playback.sources.0.url', $public);
        $this->assertSame($origin, $source->fresh()->url);
    }

    #[DataProvider('entitlements')]
    public function test_entitled_playback_is_resolved_and_guest_access_stays_blocked(string $entitlement): void
    {
        $movie = Movie::factory()->create([
            'is_free' => false, 'is_premium' => $entitlement === 'subscription',
            'price_buy' => $entitlement === 'purchase' ? 12000 : null,
            'price_rent' => $entitlement === 'rental' ? 5000 : null,
            'download_enabled' => false,
        ]);
        $this->source($movie, self::ORIGIN.'/tenant:nbx/paid.mp4');
        $this->getJson("/api/v1/player/{$movie->id}")->assertUnauthorized()->assertJsonMissingPath('videoUrl');
        $user = User::factory()->create();
        if ($entitlement === 'purchase') {
            UserPurchase::create(['user_id' => $user->id, 'purchasable_type' => Movie::class, 'purchasable_id' => $movie->id, 'purchased_at' => now()]);
        } elseif ($entitlement === 'rental') {
            UserRental::create(['user_id' => $user->id, 'rentable_type' => Movie::class, 'rentable_id' => $movie->id, 'rented_at' => now(), 'expires_at' => now()->addDay(), 'is_active' => true]);
        } else {
            $plan = SubscriptionPlan::create(['name' => 'Monthly', 'slug' => 'monthly', 'duration_days' => 30, 'price' => 10000, 'is_active' => true]);
            UserSubscription::create(['user_id' => $user->id, 'subscription_plan_id' => $plan->id, 'started_at' => now(), 'expires_at' => now()->addMonth(), 'status' => 'ACTIVE']);
        }
        $this->actingAs($user, 'sanctum')->getJson("/api/v1/player/{$movie->id}")
            ->assertOk()->assertJsonPath('videoUrl', self::PUBLIC_BASE.'/tenant:nbx/paid.mp4');
    }

    public static function entitlements(): array
    {
        return [['purchase'], ['rental'], ['subscription']];
    }

    private function source(Model $owner, string $url, array $attributes = []): VideoSource
    {
        // Existing rows are the subject of this fix; do not invoke ingestion jobs.
        return VideoSource::withoutEvents(fn () => $owner->videoSources()->create(array_merge([
            'type' => 'contabo_object_storage', 'url' => $url, 'format' => 'mp4',
            'quality' => '480p', 'media_role' => 'playback_progressive',
            'is_primary' => true, 'is_active' => true,
        ], $attributes)));
    }
}
