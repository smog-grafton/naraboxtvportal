<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Genre;
use App\Models\Movie;
use App\Models\Season;
use App\Models\TVShow;
use App\Models\User;
use App\Models\VJ;
use App\Models\WatchHistory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** TV Movies / TV Shows pages and the personal "Because you watched" row. Uses the existing test schema. */
class TvCatalogTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);
        Cache::flush();
    }

    public function test_movies_page_has_a_spotlight_genre_and_vj_rows_and_no_series_mirrors(): void
    {
        $genre = Genre::factory()->create(['name' => 'Catalog Thriller', 'slug' => 'catalog-thriller']);
        $vj = VJ::factory()->create(['name' => 'VJ Catalog', 'is_active' => true]);
        $movies = Movie::factory()->count(6)->create(['media_type' => 'MOVIE', 'vj_id' => $vj->id, 'trending_score' => 900000]);
        $movies->each(fn (Movie $movie) => $movie->genres()->attach($genre->id));
        $mirror = Movie::factory()->create(['title' => 'Mirror Only Series', 'media_type' => 'SERIES', 'trending_score' => 999999]);
        $inactive = Movie::factory()->create(['title' => 'Hidden Catalog Movie', 'is_active' => false, 'trending_score' => 999999]);

        $data = $this->getJson('/api/v1/tv/catalog?type=movie')->assertOk()->json('data');

        $this->assertSame('movie', $data['type']);
        $this->assertNotEmpty($data['spotlight']);
        $rails = collect($data['rails'])->keyBy('id');
        $this->assertTrue($rails->has('new-arrivals'));
        $this->assertSame('genre', $rails->get('genre-catalog-thriller')['kind'] ?? null);
        $this->assertSame('Catalog Thriller Movies', $rails->get('genre-catalog-thriller')['title']);
        $this->assertSame('Translated by VJ Catalog', $rails->get('vj-'.$vj->id)['title'] ?? null);

        $everyId = collect($data['rails'])->flatMap(fn ($rail) => collect($rail['items'])->pluck('entity_id'))
            ->concat(collect($data['spotlight'])->pluck('entity_id'));
        $this->assertNotContains($mirror->id, $everyId->all());
        $this->assertNotContains($inactive->id, $everyId->all());
        $this->assertTrue(collect($data['rails'])->every(fn ($rail) => collect($rail['items'])->every(fn ($item) => $item['type'] === 'movie')));
    }

    public function test_shows_page_leads_with_new_episodes_and_seasons(): void
    {
        $playable = ['is_active' => true, 'publication_status' => 'published', 'video_url' => 'https://cdn.example.test/e.mp4'];
        $fresh = TVShow::factory()->create(['title' => 'Fresh Episodes Show']);
        $season = Season::query()->create(['tv_show_id' => $fresh->id, 'number' => 1, 'title' => 'Season 1']);
        Episode::query()->create(['season_id' => $season->id, 'number' => 1, 'title' => 'Pilot'] + $playable);
        $stale = TVShow::factory()->create(['title' => 'Quiet Show']);
        $oldSeason = Season::query()->create(['tv_show_id' => $stale->id, 'number' => 1, 'title' => 'Season 1']);
        $old = Episode::query()->create(['season_id' => $oldSeason->id, 'number' => 1, 'title' => 'Old'] + $playable);
        $old->forceFill(['created_at' => now()->subMonth()])->saveQuietly();
        // A "coming soon" placeholder is not news.
        $soon = TVShow::factory()->create(['title' => 'Coming Soon Show']);
        $soonSeason = Season::query()->create(['tv_show_id' => $soon->id, 'number' => 1, 'title' => 'Season 1']);
        Episode::query()->create(['season_id' => $soonSeason->id, 'number' => 1, 'title' => 'Soon', 'is_active' => true, 'publication_status' => 'published']);

        $rails = collect($this->getJson('/api/v1/tv/catalog?type=tv_show')->assertOk()->json('data.rails'))->keyBy('id');

        $this->assertSame('new-episodes', $rails->keys()->first());
        $this->assertSame('New Episodes & Seasons', $rails['new-episodes']['title']);
        $items = collect($rails['new-episodes']['items']);
        $this->assertContains($fresh->id, $items->pluck('entity_id')->all());
        $this->assertNotContains($stale->id, $items->pluck('entity_id')->all());
        $this->assertNotContains($soon->id, $items->pluck('entity_id')->all());
        $this->assertSame('tv_show', $items->first()['type']);
        $this->assertSame('New Series', $items->firstWhere('entity_id', $fresh->id)['freshness']['label']);
    }

    public function test_home_suggests_titles_because_of_the_last_one_watched(): void
    {
        $genre = Genre::factory()->create(['name' => 'Because Genre', 'slug' => 'because-genre']);
        $user = User::factory()->create();
        $watched = Movie::factory()->create(['title' => 'Watched Source - VJ Junior', 'media_type' => 'MOVIE']);
        $watched->genres()->attach($genre->id);
        Movie::factory()->count(6)->create(['media_type' => 'MOVIE'])->each(fn (Movie $movie) => $movie->genres()->attach($genre->id));
        WatchHistory::query()->create([
            'user_id' => $user->id,
            'media_id' => $watched->id,
            'media_type' => 'MOVIE',
            'progress_seconds' => 600,
            'total_seconds' => 5400,
            'last_watched_at' => now(),
        ]);

        $rails = collect($this->actingAs($user, 'sanctum')->getJson('/api/v1/tv/home')->assertOk()->json('data.rails'))->keyBy('id');

        $this->assertTrue($rails->has('because-you-watched'));
        $this->assertSame('Because you watched Watched Source', $rails['because-you-watched']['title']);
        $this->assertNotContains($watched->id, collect($rails['because-you-watched']['items'])->pluck('entity_id')->all());
        $this->assertGreaterThanOrEqual(4, count($rails['because-you-watched']['items']));
    }
}
