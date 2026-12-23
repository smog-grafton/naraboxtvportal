<?php

namespace Tests\Feature;

use App\Models\Genre;
use App\Models\Movie;
use App\Models\User;
use App\Models\WatchHistory;
use App\Models\VJ;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecommendationApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);
    }

    public function test_personalized_recommendations_use_viewing_preferences_and_exclude_completed_titles(): void
    {
        $action = Genre::factory()->create(['name' => 'Action']);
        $drama = Genre::factory()->create(['name' => 'Drama']);
        $user = User::factory()->create(['name' => 'Isaac Kato']);
        $completed = Movie::factory()->create(['title' => 'Completed Action']);
        $completed->genres()->attach($action->id);
        $relevant = Movie::factory()->create(['title' => 'Fresh Action', 'views_count' => 30]);
        $relevant->genres()->attach($action->id);
        $unrelated = Movie::factory()->create(['title' => 'Popular Drama', 'views_count' => 999999]);
        $unrelated->genres()->attach($drama->id);

        WatchHistory::query()->create([
            'user_id' => $user->id,
            'media_id' => $completed->id,
            'media_type' => 'MOVIE',
            'progress_seconds' => 600,
            'total_seconds' => 600,
            'last_watched_at' => now(),
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/discovery/recommendations?type=movie&limit=4');

        $response->assertOk()
            ->assertJsonPath('meta.personalized', true)
            ->assertJsonPath('meta.title', 'Recommended for Isaac')
            ->assertJsonPath('data.0.id', $relevant->id)
            ->assertJsonPath('data.0.recommendation_reason', 'Because you enjoy Action');

        $this->assertNotContains($completed->id, collect($response->json('data'))->pluck('id')->all());
        $this->assertContains($unrelated->id, collect($response->json('data'))->pluck('id')->all());
    }

    public function test_guest_recommendations_are_diverse_safe_fallbacks_with_no_private_heading(): void
    {
        $first = Movie::factory()->create(['views_count' => 20]);
        $second = Movie::factory()->create(['views_count' => 10]);

        $response = $this->getJson('/api/v1/discovery/recommendations?type=movie&limit=2');

        $response->assertOk()
            ->assertJsonPath('meta.personalized', false)
            ->assertJsonPath('meta.title', 'Recommended for You');
        $this->assertSame([$first->id, $second->id], collect($response->json('data'))->pluck('id')->all());
    }

    public function test_an_email_like_name_is_never_exposed_in_a_recommendation_heading(): void
    {
        $user = User::factory()->create(['name' => 'isaac@example.com']);
        Movie::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/discovery/recommendations')
            ->assertOk()
            ->assertJsonPath('meta.title', 'Recommended for You');
    }

    public function test_discovery_requires_meaningful_distinct_viewing_before_identifying_a_vj(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $vj = VJ::factory()->create(['name' => 'VJ Mark']);
        $first = Movie::factory()->create(['vj_id' => $vj->id]);
        $second = Movie::factory()->create(['vj_id' => $vj->id]);
        foreach ([[$first, 180], [$second, 5]] as [$movie, $progress]) {
            WatchHistory::query()->create(['user_id' => $user->id, 'media_id' => $movie->id, 'media_type' => 'MOVIE', 'progress_seconds' => $progress, 'total_seconds' => 600, 'last_watched_at' => now()]);
        }
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/discovery/recommendations?discovery=1')
            ->assertOk()->assertJsonPath('meta.personalized', true)->assertJsonPath('meta.favorite_vjs', []);
        WatchHistory::query()->where('user_id', $user->id)->where('media_id', $second->id)->update(['progress_seconds' => 180]);
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/discovery/recommendations?discovery=1')
            ->assertOk()->assertJsonPath('meta.favorite_vjs.0.id', $vj->id);
        $this->actingAs($other, 'sanctum')->getJson('/api/v1/discovery/recommendations?discovery=1')
            ->assertOk()->assertJsonPath('meta.personalized', false)->assertJsonPath('meta.favorite_vjs', []);
    }
}
