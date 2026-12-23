<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\TVShow;
use App\Models\VJ;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchRelevanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);
    }

    public function test_partial_title_match_beats_popular_incidental_matches(): void
    {
        $expected = Movie::factory()->create([
            'title' => 'Motor City',
            'description' => 'A crime story.',
            'trending_score' => 1,
            'views_count' => 1,
            'rating' => 4.0,
        ]);

        Movie::factory()->create([
            'title' => 'Fastest Machines Alive',
            'description' => 'A motor documentary.',
            'trending_score' => 999_999,
            'views_count' => 999_999,
            'rating' => 10.0,
        ]);

        $this->getJson('/api/v1/search?q=motor')
            ->assertOk()
            ->assertJsonPath('data.archives.0.id', (string) $expected->id)
            ->assertJsonPath('data.archives.0.title', 'Motor City');
    }

    public function test_hidden_catalogue_items_do_not_leak_into_search(): void
    {
        Movie::factory()->create([
            'title' => 'Motor City Removed',
            'content_status' => 'dmca_removed',
        ]);

        $this->getJson('/api/v1/search?q=motor')
            ->assertOk()
            ->assertJsonCount(0, 'data.archives');
    }

    public function test_conservative_typo_tolerance_recovers_a_multi_word_title(): void
    {
        $expected = Movie::factory()->create([
            'title' => 'Motor City',
            'description' => 'A crime story.',
            'trending_score' => 0,
        ]);

        Movie::factory()->create([
            'title' => 'City of Glass',
            'description' => 'A different city story.',
            'trending_score' => 999_999,
        ]);

        $this->getJson('/api/v1/search?q=motro%20city')
            ->assertOk()
            ->assertJsonPath('data.archives.0.id', (string) $expected->id)
            ->assertJsonPath('data.archives.0.title', 'Motor City');
    }

    public function test_exact_title_beats_prefix_and_contains_title_matches(): void
    {
        $exact = Movie::factory()->create(['title' => 'Motor', 'trending_score' => 0]);
        $prefix = Movie::factory()->create(['title' => 'Motor City', 'trending_score' => 999]);
        $contains = Movie::factory()->create(['title' => 'The Motor Story', 'trending_score' => 999_999]);

        $response = $this->getJson('/api/v1/search?q=motor')->assertOk();
        $ids = collect($response->json('data.archives'))->pluck('id')->all();

        $this->assertSame([(string) $exact->id, (string) $prefix->id, (string) $contains->id], array_slice($ids, 0, 3));
    }

    public function test_vj_and_tv_show_results_use_the_same_canonical_search_endpoint(): void
    {
        $vj = VJ::factory()->create(['name' => 'VJ Stubborn']);
        $show = TVShow::factory()->create(['title' => 'Motor City Files']);

        $this->getJson('/api/v1/search?q=stubborn')
            ->assertOk()
            ->assertJsonPath('data.people.0.id', (string) $vj->id);

        $this->getJson('/api/v1/search?q=motor')
            ->assertOk()
            ->assertJsonPath('data.archives.0.id', (string) $show->id)
            ->assertJsonPath('data.archives.0.media_type', 'TV_SHOW');
    }

    public function test_title_with_vj_suffix_is_ranked_as_the_exact_catalogue_movie(): void
    {
        $vj = VJ::factory()->create(['name' => 'VJ Mark']);
        $expected = Movie::factory()->create([
            'title' => 'The Man Who Knew Infinity',
            'vj_id' => $vj->id,
            'trending_score' => 0,
        ]);

        Movie::factory()->count(140)->create([
            'description' => 'The popular man everyone knew.',
            'trending_score' => 999_999,
        ]);

        $response = $this->getJson('/api/v1/search?q=The%20Man%20Who%20Knew%20Infinity%20-%20vj%20mark')
            ->assertOk()
            ->assertJsonPath('data.archives.0.id', (string) $expected->id)
            ->assertJsonPath('data.archives.0.title', 'The Man Who Knew Infinity');

        $this->assertArrayNotHasKey('_search_score', $response->json('data.archives.0'));
    }

    public function test_leading_article_variation_keeps_the_matching_title_first(): void
    {
        $expected = Movie::factory()->create([
            'title' => 'Great Wall',
            'trending_score' => 0,
            'rating' => 1,
        ]);
        Movie::factory()->create([
            'title' => 'Beyond the Great Wall',
            'trending_score' => 999_999,
            'rating' => 10,
        ]);

        $this->getJson('/api/v1/search?q=the%20great%20wall')
            ->assertOk()
            ->assertJsonPath('data.archives.0.id', (string) $expected->id)
            ->assertJsonPath('data.archives.0.title', 'Great Wall');
    }

    public function test_catalogue_title_that_already_contains_vj_suffix_is_not_removed_from_results(): void
    {
        $vj = VJ::factory()->create(['name' => 'VJ Mark']);
        $expected = Movie::factory()->create([
            'title' => 'The Man Who Knew Infinity - VJ Mark',
            'vj_id' => $vj->id,
            'trending_score' => 0,
        ]);
        Movie::factory()->create([
            'title' => 'The Man Who Sold the World',
            'description' => 'Infinity is a mathematical concept.',
            'trending_score' => 999_999,
        ]);

        $this->getJson('/api/v1/search?q=The%20Man%20Who%20Knew%20Infinity%20-%20vj%20mark')
            ->assertOk()
            ->assertJsonPath('data.archives.0.id', (string) $expected->id)
            ->assertJsonPath('data.archives.0.title', 'The Man Who Knew Infinity - VJ Mark');
    }
}
