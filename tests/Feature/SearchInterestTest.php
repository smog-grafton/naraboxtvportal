<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Services\Search\SearchInterestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SearchInterestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);
    }

    public function test_only_qualified_catalogue_selections_are_recorded_and_deduplicated(): void
    {
        $movie = Movie::factory()->create(['title' => 'Qualified Search Title']);
        $token = $this->getJson('/api/v1/search?q=Qualified%20Search%20Title')->assertOk()->json('data.archives.0.search_selection_token');
        $payload = ['entity_type' => 'movie', 'entity_id' => $movie->id, 'selection_token' => $token, 'query' => 'private@example.com'];
        $this->postJson('/api/v1/search/selections', [...$payload, 'selection_token' => 'invalid'])->assertNoContent();
        $this->assertDatabaseCount('search_interest_events', 0);
        $this->postJson('/api/v1/search/selections', $payload)->assertNoContent();
        $this->postJson('/api/v1/search/selections', $payload)->assertNoContent();
        $this->postJson('/api/v1/search/selections', ['entity_type' => 'movie', 'entity_id' => 99999999, 'selection_token' => $token])->assertNoContent();
        $this->postJson('/api/v1/search/selections', ['entity_type' => 'query', 'entity_id' => 1, 'selection_token' => $token])->assertUnprocessable();

        $rows = DB::table('search_interest_events')->get();
        $this->assertCount(1, $rows);
        $this->assertStringNotContainsString('private@example.com', json_encode($rows));
        $this->assertStringNotContainsString('127.0.0.1', json_encode($rows));
        $this->getJson('/api/v1/search/popular')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_missing_analytics_table_leaves_search_interest_endpoints_safe(): void
    {
        Cache::flush();
        \Illuminate\Support\Facades\Schema::shouldReceive('hasTable')->once()->with('search_interest_events')->andReturn(false);
        $this->getJson('/api/v1/search/popular')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/search/selections', [
            'entity_type' => 'movie', 'entity_id' => 1, 'selection_token' => 'unused',
        ])->assertNoContent();
    }

    public function test_search_selection_tokens_are_scoped_and_expire(): void
    {
        $service = app(SearchInterestService::class);
        $token = $service->token('movie', 123);
        $this->assertTrue($service->validToken('movie', 123, $token));
        $this->assertFalse($service->validToken('movie', 124, $token));
        $this->assertFalse($service->validToken('tv_show', 123, $token));
        $this->travel(16)->minutes();
        $this->assertFalse($service->validToken('movie', 123, $token));
        $this->travelBack();
    }

    public function test_popularity_requires_three_distinct_viewers_and_rechecks_visibility(): void
    {
        $movie = Movie::factory()->create(['title' => 'Qualified title']);
        $service = app(SearchInterestService::class);
        $service->record('movie', $movie->id, '192.0.2.1');
        $service->record('movie', $movie->id, '192.0.2.1');
        $service->record('movie', $movie->id, '192.0.2.2');
        $this->assertCount(0, $service->popular());
        $service->record('movie', $movie->id, '192.0.2.3');
        Cache::flush();
        $this->getJson('/api/v1/search/popular')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.content.id', $movie->id);
        $movie->update(['content_status' => 'dmca_removed']);
        $this->getJson('/api/v1/search/popular')->assertOk()->assertJsonCount(0, 'data');
    }
}
