<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Genre;
use App\Models\Movie;
use App\Models\TVShow;
use App\Models\VJ;
use App\Services\CatalogMetadataPresenter;
use App\Services\TmdbService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The redesigned TV home: genre spotlights and VJ collections that reach the
 * whole catalogue, title logos for the hero, and no news on TV.
 */
class TvHomeDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);
    }

    public function test_home_has_genre_spotlights_and_vj_collections_but_no_news(): void
    {
        $action = Genre::factory()->create(['name' => 'Action', 'slug' => 'action']);
        $junior = VJ::factory()->create(['name' => 'VJ Junior', 'is_active' => true]);
        Movie::factory()->count(5)->create(['media_type' => 'MOVIE', 'vj_id' => $junior->id])
            ->each(fn (Movie $movie) => $movie->genres()->attach($action->id));
        Article::query()->forceCreate([
            'title' => 'Platform news', 'slug' => 'platform-news', 'excerpt' => 'News', 'author' => 'NaraBox', 'is_published' => true, 'date' => now(),
        ]);

        $rails = collect($this->getJson('/api/v1/tv/home')->assertOk()->json('data.rails'));

        $genreRail = $rails->firstWhere('id', 'genre-action');
        $this->assertNotNull($genreRail, 'An Action spotlight rail is present.');
        $this->assertSame('Action Spotlight', $genreRail['title']);
        $this->assertGreaterThanOrEqual(4, count($genreRail['items']));

        $vjRail = $rails->firstWhere('id', 'vj-'.$junior->id);
        $this->assertNotNull($vjRail, 'A VJ collection rail is present.');
        $this->assertSame('More from VJ Junior', $vjRail['title']);

        $this->assertNull($rails->firstWhere('id', 'editorial-picks'), 'News is no longer part of the TV home.');
    }

    public function test_cards_carry_logo_preview_and_year(): void
    {
        $movie = Movie::factory()->create([
            'media_type' => 'MOVIE',
            'logo' => 'https://image.tmdb.org/t/p/w500/logo.png',
            'preview_url' => 'https://cdn.example.com/previews/1.mp4',
            'release_date' => '2019-04-12',
            'trending_score' => 999,
        ]);
        $show = TVShow::factory()->create(['logo' => '/abc123.png', 'trending_score' => 999]);

        $items = collect($this->getJson('/api/v1/tv/home')->assertOk()->json('data.rails'))->flatMap(fn ($rail) => $rail['items']);
        $card = $items->firstWhere('id', 'movie-'.$movie->id);
        $this->assertSame('https://image.tmdb.org/t/p/w500/logo.png', $card['logo']);
        $this->assertSame('https://cdn.example.com/previews/1.mp4', $card['preview_url']);
        $this->assertSame(2019, $card['release_year']);

        $showCard = $items->firstWhere('id', 'tv-show-'.$show->id);
        $this->assertSame('https://image.tmdb.org/t/p/w500/abc123.png', $showCard['logo']);
    }

    public function test_logo_picker_prefers_english_png_then_votes(): void
    {
        $this->assertNull(TmdbService::pickLogoPath([]));
        $this->assertNull(TmdbService::pickLogoPath([['file_path' => '/fr.png', 'iso_639_1' => 'fr']]));
        $this->assertSame('/en.png', TmdbService::pickLogoPath([
            ['file_path' => '/neutral.png', 'iso_639_1' => null, 'vote_average' => 9],
            ['file_path' => '/en.svg', 'iso_639_1' => 'en', 'vote_average' => 10],
            ['file_path' => '/en.png', 'iso_639_1' => 'en', 'vote_average' => 5],
        ]));
        $this->assertSame('/best.png', TmdbService::pickLogoPath([
            ['file_path' => '/ok.png', 'iso_639_1' => 'en', 'vote_average' => 5, 'width' => 900],
            ['file_path' => '/best.png', 'iso_639_1' => 'en', 'vote_average' => 6, 'width' => 400],
        ]));
        $this->assertNull(CatalogMetadataPresenter::logoUrl(''));
        $this->assertSame('https://image.tmdb.org/t/p/w500/x.png', CatalogMetadataPresenter::logoUrl('/x.png'));
    }
}
