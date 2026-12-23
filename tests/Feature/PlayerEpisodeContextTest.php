<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\TVShow;
use App\Models\VideoSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The TV player names episodes, steps over episodes that have no video yet and
 * tells viewers they are "coming soon" instead of showing an error.
 */
class PlayerEpisodeContextTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://usc1.contabostorage.com';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('media.contabo_public_proxy', [
            'enabled' => true,
            'origin_host' => 'usc1.contabostorage.com',
            'public_base_url' => 'https://con-nbx.naraboxtv.com',
        ]);
        Http::preventStrayRequests();
        $this->withHeader(config('api.header', 'X-API-KEY'), (string) config('api.key'));
    }

    public function test_player_reports_previous_and_upcoming_episodes_around_gaps(): void
    {
        $show = TVShow::factory()->create(['is_free' => true, 'certificate' => 'TV-14', 'description' => 'A family saga.']);
        $seasonOne = $show->seasons()->create(['number' => 1, 'title' => 'Season 1']);
        $seasonTwo = $show->seasons()->create(['number' => 2, 'title' => 'Season 2']);
        $e1 = $this->episode($seasonOne, 1, 'Arrival', withSource: true);
        $e2 = $this->episode($seasonOne, 2, 'Episode 2', withSource: false);
        $e3 = $this->episode($seasonOne, 3, 'The Deal', withSource: true);
        $s2e1 = $this->episode($seasonTwo, 1, 'Return', withSource: true);

        $this->getJson("/api/v1/player/{$show->id}?media_type=TV_SHOW&episode={$e1->id}")
            ->assertOk()
            ->assertJsonPath('movie.certificate', 'TV-14')
            ->assertJsonPath('movie.description', 'A family saga.')
            ->assertJsonPath('episode.seasonNumber', 1)
            ->assertJsonPath('previousEpisode', null)
            ->assertJsonPath('nextEpisode.id', $e3->id)
            ->assertJsonPath('upcomingEpisode.id', $e2->id)
            ->assertJsonPath('upcomingEpisode.available', false);

        $this->getJson("/api/v1/player/{$show->id}?media_type=TV_SHOW&episode={$e3->id}")
            ->assertOk()
            ->assertJsonPath('previousEpisode.id', $e1->id)
            ->assertJsonPath('nextEpisode.id', $s2e1->id)
            ->assertJsonPath('nextEpisode.seasonNumber', 2)
            ->assertJsonPath('upcomingEpisode.id', $s2e1->id)
            ->assertJsonPath('upcomingEpisode.available', true);
    }

    public function test_episode_without_a_source_is_reported_as_coming_soon_with_alternatives(): void
    {
        $show = TVShow::factory()->create(['is_free' => true]);
        $season = $show->seasons()->create(['number' => 1, 'title' => 'Season 1']);
        $e1 = $this->episode($season, 1, 'Arrival', withSource: true);
        $e2 = $this->episode($season, 2, 'Episode 2', withSource: false);
        $e3 = $this->episode($season, 3, 'The Deal', withSource: true);

        $this->getJson("/api/v1/player/{$show->id}?media_type=TV_SHOW&episode={$e2->id}")
            ->assertNotFound()
            ->assertJsonPath('requiresVideoSource', true)
            ->assertJsonPath('code', 'VIDEO_SOURCE_PENDING')
            ->assertJsonPath('media_type', 'TV_SHOW')
            ->assertJsonPath('title', $show->title)
            ->assertJsonPath('episode.id', $e2->id)
            ->assertJsonPath('episode.number', 2)
            ->assertJsonPath('previousEpisode.id', $e1->id)
            ->assertJsonPath('nextEpisode.id', $e3->id)
            ->assertJsonMissingPath('videoUrl');

        $this->getJson("/api/v1/tv-shows/{$show->id}")
            ->assertOk()
            ->assertJsonPath('seasons.0.episodes.0.is_available', true)
            ->assertJsonPath('seasons.0.episodes.1.is_available', false)
            ->assertJsonPath('seasons.0.episodes.1.videoUrl', null);
    }

    public function test_movie_details_expose_the_maturity_certificate(): void
    {
        $movie = Movie::factory()->create(['is_free' => true, 'certificate' => 'PG-13', 'download_enabled' => false]);
        $this->source($movie, self::ORIGIN.'/tenant:nbx/movie.mp4');

        $this->getJson("/api/v1/movies/{$movie->id}")->assertOk()->assertJsonPath('certificate', 'PG-13');
        $this->getJson("/api/v1/player/{$movie->id}?media_type=MOVIE")
            ->assertOk()
            ->assertJsonPath('movie.certificate', 'PG-13')
            ->assertJsonPath('previousEpisode', null)
            ->assertJsonPath('upcomingEpisode', null);
    }

    private function episode(Model $season, int $number, string $title, bool $withSource): Episode
    {
        $episode = $season->episodes()->create(['number' => $number, 'title' => $title, 'download_enabled' => false]);
        if ($withSource) {
            $this->source($episode, self::ORIGIN."/tenant:nbx/episode-{$season->number}-{$number}.mp4");
        }

        return $episode;
    }

    private function source(Model $owner, string $url): VideoSource
    {
        return VideoSource::withoutEvents(fn () => $owner->videoSources()->create([
            'type' => 'contabo_object_storage', 'url' => $url, 'format' => 'mp4',
            'quality' => '480p', 'media_role' => 'playback_progressive',
            'is_primary' => true, 'is_active' => true,
        ]));
    }
}
