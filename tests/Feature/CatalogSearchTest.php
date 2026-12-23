<?php

namespace Tests\Feature;

use App\Models\Genre;
use App\Models\Movie;
use App\Models\TVShow;
use App\Models\User;
use App\Models\VJ;
use App\Models\WatchHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Typo-tolerant, personal search: finding what the viewer meant. */
class CatalogSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);
    }

    private function movie(string $title, array $attributes = []): Movie
    {
        return Movie::factory()->create(['title' => $title, 'description' => 'A film.', 'trending_score' => 0, 'views_count' => 0, 'rating' => 5, ...$attributes]);
    }

    private function search(string $query): \Illuminate\Testing\TestResponse
    {
        return $this->getJson('/api/v1/search?q='.rawurlencode($query))->assertOk();
    }

    public function test_a_misspelt_title_is_found_and_the_right_spelling_is_offered(): void
    {
        $expected = $this->movie('Zootopia - VJ Junior', ['logo' => '/abc123.png', 'certificate' => 'PG']);
        $this->movie('Superman');

        $this->search('zotopia')
            ->assertJsonPath('data.archives.0.id', (string) $expected->id)
            ->assertJsonPath('data.archives.0.logo', 'https://image.tmdb.org/t/p/w500/abc123.png')
            ->assertJsonPath('data.archives.0.certificate', 'PG')
            ->assertJsonPath('data.archives.0.slug', $expected->slug)
            ->assertJsonPath('meta.match', 'close')
            ->assertJsonPath('meta.did_you_mean', 'Zootopia');
    }

    public function test_a_correct_title_is_not_second_guessed(): void
    {
        $this->movie('Zootopia - VJ Junior');

        $this->search('zootopia')->assertJsonPath('meta.match', 'exact')->assertJsonPath('meta.did_you_mean', null);
        $this->search('zooto')->assertJsonPath('meta.match', 'exact')->assertJsonPath('meta.did_you_mean', null);
    }

    public function test_spacing_does_not_matter_and_passing_mentions_are_left_out(): void
    {
        $expected = $this->movie('Spider-Man: No Way Home');
        $this->movie('Omar', ['description' => 'A man afraid of a spider.', 'trending_score' => 999_999]);

        foreach (['spiderman', 'spider man', 'spidrman'] as $query) {
            $this->search($query)
                ->assertJsonCount(1, 'data.archives')
                ->assertJsonPath('data.archives.0.id', (string) $expected->id);
        }
    }

    public function test_descriptions_still_help_when_no_title_matches(): void
    {
        $expected = $this->movie('Omar', ['description' => 'A shepherd who fears spiders.']);

        $this->search('shepherd')->assertJsonPath('data.archives.0.id', (string) $expected->id);
    }

    public function test_the_named_vj_leads_and_other_versions_follow(): void
    {
        $junior = VJ::factory()->create(['name' => 'VJ Junior']);
        $emmy = VJ::factory()->create(['name' => 'VJ Emmy']);
        $popular = $this->movie('Zootopia - VJ Emmy', ['vj_id' => $emmy->id, 'trending_score' => 999_999]);
        $wanted = $this->movie('Zootopia - VJ Junior', ['vj_id' => $junior->id]);
        $this->movie('Nocturne - VJ Junior', ['vj_id' => $junior->id, 'trending_score' => 999_999]);

        foreach (['vj junior zootopia', 'zotopia junior'] as $query) {
            $ids = collect($this->search($query)->json('data.archives'))->pluck('id')->all();
            $this->assertSame([(string) $wanted->id, (string) $popular->id], array_slice($ids, 0, 2), $query);
        }
    }

    public function test_a_vj_name_brings_up_the_vj_and_their_most_watched_titles(): void
    {
        $junior = VJ::factory()->create(['name' => 'VJ Junior']);
        $quiet = $this->movie('Aftermath', ['vj_id' => $junior->id]);
        $popular = $this->movie('Nocturne', ['vj_id' => $junior->id, 'trending_score' => 5_000]);

        $response = $this->search('vj junior');
        $this->assertSame([(string) $popular->id, (string) $quiet->id], collect($response->json('data.archives'))->pluck('id')->all());
        $response->assertJsonPath('data.people.0.id', (string) $junior->id);

        $this->search('vj juniour')->assertJsonPath('data.people.0.id', (string) $junior->id);
    }

    public function test_equal_matches_follow_what_the_viewer_watches(): void
    {
        $action = Genre::factory()->create(['name' => 'Action']);
        $romance = Genre::factory()->create(['name' => 'Romance']);
        $seen = $this->movie('Heartstrings');
        $seen->genres()->attach($romance);
        $fight = $this->movie('Midnight Fighters', ['views_count' => 20]);
        $fight->genres()->attach($action);
        $lovers = $this->movie('Midnight Admirers');
        $lovers->genres()->attach($romance);

        $this->search('midnight')->assertJsonPath('data.archives.0.id', (string) $fight->id);

        $viewer = User::factory()->create();
        WatchHistory::create(['user_id' => $viewer->id, 'media_id' => $seen->id, 'media_type' => 'MOVIE', 'progress_seconds' => 3000, 'total_seconds' => 6000, 'last_watched_at' => now()]);
        Sanctum::actingAs($viewer);

        $this->search('midnight')->assertJsonPath('data.archives.0.id', (string) $lovers->id);
        // Taste never beats the better match.
        $this->search('midnight fighters')->assertJsonPath('data.archives.0.id', (string) $fight->id);
    }

    public function test_a_search_without_results_still_offers_something_to_watch(): void
    {
        $this->movie('Nocturne', ['trending_score' => 100]);
        TVShow::factory()->create(['title' => 'Silo']);

        $response = $this->search('qqqqxxz')
            ->assertJsonCount(0, 'data.archives')
            ->assertJsonPath('meta.match', 'none')
            ->assertJsonPath('data.related.heading', 'Popular on NaraBox');
        $this->assertCount(2, $response->json('data.related.archives'));
    }

    public function test_new_renamed_and_hidden_titles_show_up_straight_away(): void
    {
        $this->movie('Nocturne');
        $this->search('zotopia')->assertJsonCount(0, 'data.archives');

        $movie = $this->movie('Zootopia');
        $this->search('zotopia')->assertJsonPath('data.archives.0.id', (string) $movie->id);

        $movie->update(['title' => 'Avengers']);
        $this->search('zotopia')->assertJsonCount(0, 'data.archives');
        $this->search('avngers')->assertJsonPath('data.archives.0.id', (string) $movie->id);

        $movie->update(['content_status' => 'dmca_removed']);
        $this->search('avngers')->assertJsonCount(0, 'data.archives');
    }

    public function test_a_paid_title_never_exposes_its_video_address(): void
    {
        $this->movie('Nocturne', ['is_free' => false, 'video_url' => 'https://cdn.example.com/nocturne.mp4']);

        $this->search('nocturne')
            ->assertJsonPath('data.archives.0.is_free', false)
            ->assertJsonPath('data.archives.0.videoUrl', null);
    }
}
