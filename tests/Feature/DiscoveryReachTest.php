<?php

namespace Tests\Feature;

use App\Models\Genre;
use App\Models\Movie;
use App\Models\User;
use App\Models\VJ;
use App\Models\WatchHistory;
use App\Services\SimilarTitlesService;
use App\Support\CatalogTitleKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * With 4,000+ titles, recommendations must reach beyond the most-viewed few
 * and must not fill a rail with several VJ translations of one film.
 */
class DiscoveryReachTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);
    }

    public function test_title_keys_ignore_the_vj_translation_suffix(): void
    {
        $this->assertSame('Tehran', CatalogTitleKey::display('Tehran - VJ Junior'));
        $this->assertSame('Ramayana: Rise of a Legend', CatalogTitleKey::display('Ramayana: Rise of a Legend - VJ Shield (Part 1)'));
        $this->assertSame('Prison Break', CatalogTitleKey::display('Prison Break - VJ Junior - Complete'));
        $this->assertSame('VJ Junior Special', CatalogTitleKey::display('VJ Junior Special'));
        $this->assertSame(CatalogTitleKey::base('Tehran - VJ Junior'), CatalogTitleKey::base('TEHRAN (VJ Ice P)'));
        $this->assertSame('prison break', CatalogTitleKey::base('Prison Break - VJ Junior - Complete'));
    }

    public function test_an_unwatched_older_title_in_the_viewers_genre_reaches_recommendations(): void
    {
        $action = Genre::factory()->create(['name' => 'Action']);
        $drama = Genre::factory()->create(['name' => 'Drama']);
        // More popular titles than the old 120-title pool could hold, so the old ranking never saw the hidden one.
        Movie::factory()->count(125)->create(['views_count' => 50_000])
            ->each(fn (Movie $movie) => $movie->genres()->attach($drama->id));
        $seen = Movie::factory()->create(['title' => 'Seen Action']);
        $seen->genres()->attach($action->id);
        $hidden = Movie::factory()->create([
            'title' => 'Forgotten Action',
            'views_count' => 0,
            'published_at' => now()->subYears(2),
            'created_at' => now()->subYears(2),
        ]);
        $hidden->genres()->attach($action->id);

        $user = User::factory()->create(['name' => 'Isaac Kato']);
        WatchHistory::query()->create([
            'user_id' => $user->id,
            'media_id' => $seen->id,
            'media_type' => 'MOVIE',
            'progress_seconds' => 900,
            'total_seconds' => 900,
            'last_watched_at' => now(),
        ]);

        $ids = collect($this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/discovery/recommendations?type=movie&limit=6')
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        $this->assertContains($hidden->id, $ids, 'A zero-view, two-year-old genre match must be reachable.');
        $this->assertNotContains($seen->id, $ids);
    }

    public function test_a_rail_shows_one_translation_per_film(): void
    {
        $first = Movie::factory()->create(['title' => 'Ramayana - VJ Shield', 'views_count' => 900]);
        $second = Movie::factory()->create(['title' => 'Ramayana - VJ Junior', 'views_count' => 800]);
        $other = Movie::factory()->create(['title' => 'Missing Link - VJ Kevo', 'views_count' => 700]);

        $ids = collect($this->getJson('/api/v1/discovery/recommendations?type=movie&limit=2')
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        $this->assertSame([$first->id, $other->id], $ids);
        $this->assertNotContains($second->id, $ids);
    }

    public function test_watch_next_skips_other_translations_and_explains_itself(): void
    {
        $thriller = Genre::factory()->create(['name' => 'Thriller']);
        $junior = VJ::factory()->create(['name' => 'VJ Junior']);
        $source = Movie::factory()->create(['title' => 'Tehran - VJ Junior', 'vj_id' => $junior->id]);
        $source->genres()->attach($thriller->id);

        $otherTranslation = Movie::factory()->create(['title' => 'Tehran - VJ Ice P']);
        $otherTranslation->genres()->attach($thriller->id);
        $sameVj = Movie::factory()->create(['title' => 'Fauda - VJ Junior', 'vj_id' => $junior->id]);
        $sameVj->genres()->attach($thriller->id);
        $genreOnly = Movie::factory()->create(['title' => 'The Night Agent']);
        $genreOnly->genres()->attach($thriller->id);

        $results = app(SimilarTitlesService::class)->forMovie($source->fresh(), 5);
        $ids = $results->pluck('id')->all();

        $this->assertNotContains($otherTranslation->id, $ids, 'Another translation of the film being watched is not "watch next".');
        $this->assertSame($sameVj->id, $results[0]->id);
        $this->assertSame('More from VJ Junior', $results[0]->recommendation_reason);
        $reasons = $results->pluck('recommendation_reason', 'id');
        $this->assertSame('Because you watched Tehran', $reasons[$genreOnly->id]);
    }
}
