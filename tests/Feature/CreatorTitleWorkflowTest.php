<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CreatorApplication;
use App\Models\CreatorPermission;
use App\Models\CreatorPlan;
use App\Models\Episode;
use App\Models\MediaLibrary;
use App\Models\Movie;
use App\Models\Season;
use App\Models\TVShow;
use App\Models\User;
use App\Models\VJ;
use App\Services\CreatorContentWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Adding, pricing, reviewing and removing titles in the creator studio. */
class CreatorTitleWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);
        CreatorPlan::query()->firstOrCreate(['slug' => 'starter'], [
            'name' => 'Starter', 'is_active' => true, 'is_default' => true,
            'creator_share_bps' => 7000, 'narabox_share_bps' => 3000,
        ]);
        foreach (['films', 'shows'] as $slug) {
            Category::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
        }
        $this->creator = $this->person('vj');
        VJ::query()->create(['name' => 'VJ Test', 'slug' => 'vj-test', 'user_id' => $this->creator->id, 'is_verified' => true]);
        $this->actingAs($this->creator->fresh(), 'sanctum');
    }

    public function test_an_episode_goes_to_review_and_can_be_approved(): void
    {
        [$show, $season, $episode] = $this->show();
        $episode->videoSources()->create(['type' => 'url', 'url' => 'https://example.test/one.mp4', 'is_active' => true, 'is_primary' => true, 'health_status' => 'healthy']);

        $this->postJson("/api/v1/creator/episodes/{$episode->id}/publish", ['publish_after_approval' => true])
            ->assertOk()->assertJsonPath('data.editorial_status', 'submitted_for_review');
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->creator->id, 'action_url' => "/creator/tv-shows/{$show->id}/seasons"]);

        $role = \App\Models\Role::query()->firstOrCreate(['name' => 'admin'], ['display_name' => 'Administrator']);
        app(CreatorContentWorkflowService::class)->moderate($episode->fresh(), User::factory()->create(['role_id' => $role->id]), 'approved');
        $this->assertSame('published', $episode->fresh()->publication_status);
        $this->assertTrue($episode->fresh()->is_active);
    }

    public function test_the_seasons_list_says_what_each_episode_still_needs(): void
    {
        [$show] = $this->show();

        $this->getJson("/api/v1/creator/tv-shows/{$show->id}/seasons")->assertOk()
            ->assertJsonPath('data.0.episodes.0.sources_count', 0)
            ->assertJsonPath('data.0.episodes.0.editorial_status', 'not_submitted');
    }

    public function test_two_episodes_cannot_share_a_number(): void
    {
        [, $season, $episode] = $this->show();
        $second = Episode::query()->create(['season_id' => $season->id, 'number' => 2, 'title' => 'Two']);

        $this->putJson("/api/v1/creator/episodes/{$second->id}", ['episode_number' => 1])->assertStatus(422);
        $this->putJson("/api/v1/creator/episodes/{$episode->id}", ['episode_number' => 1, 'title' => 'Renamed'])->assertOk();
    }

    public function test_prices_stay_inside_the_limits_but_an_old_price_may_stay(): void
    {
        $this->postJson('/api/v1/creator/movies', ['category_id' => $this->films(), 'title' => 'Too dear', 'price_buy' => 900000])->assertStatus(422)->assertJsonValidationErrors('price_buy');
        $id = $this->postJson('/api/v1/creator/movies', ['category_id' => $this->films(), 'title' => 'Fair', 'price_buy' => 2000])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/creator/movies/{$id}", ['price_rent' => 90000])->assertStatus(422);

        Movie::query()->whereKey($id)->update(['price_buy' => 9000]);
        $this->postJson("/api/v1/creator/movies/{$id}", ['title' => 'Fair again', 'price_buy' => 9000])->assertOk();
    }

    public function test_a_removed_draft_leaves_the_list_and_a_live_title_only_comes_down(): void
    {
        $draft = $this->postJson('/api/v1/creator/movies', ['category_id' => $this->films(), 'title' => 'Mistake'])->assertCreated()->json('data.id');
        $live = $this->postJson('/api/v1/creator/movies', ['category_id' => $this->films(), 'title' => 'Live'])->assertCreated()->json('data.id');
        Movie::query()->whereKey($live)->update(['is_active' => true, 'publication_status' => 'published', 'published_at' => now()]);

        $this->deleteJson("/api/v1/creator/movies/{$draft}")->assertOk()->assertJsonPath('data.removed', true);
        $this->deleteJson("/api/v1/creator/movies/{$live}")->assertOk()->assertJsonPath('data.removed', false);

        $this->getJson('/api/v1/creator/movies')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $live);
        $this->assertDatabaseHas('movies', ['id' => $draft]);
    }

    public function test_a_library_credits_a_vj_and_keeps_the_ownership(): void
    {
        $vj = VJ::query()->sole();
        $owner = $this->person('media_library');
        $library = MediaLibrary::query()->create(['name' => 'City Library', 'slug' => 'city-library', 'user_id' => $owner->id]);

        $id = $this->actingAs($owner->fresh(), 'sanctum')
            ->postJson('/api/v1/creator/movies', ['category_id' => $this->films(), 'title' => 'Translated', 'vj_id' => $vj->id])->assertCreated()->json('data.id');

        $this->assertDatabaseHas('movies', ['id' => $id, 'vj_id' => $vj->id, 'media_library_id' => $library->id]);
    }

    public function test_a_title_logo_can_be_uploaded_replaced_and_taken_away(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $id = $this->post('/api/v1/creator/movies', [
            'category_id' => $this->films(), 'title' => 'With logo', 'logo' => \Illuminate\Http\UploadedFile::fake()->image('logo.png', 400, 160),
        ])->assertCreated()->json('data.id');
        $this->assertStringStartsWith('logos/', Movie::query()->findOrFail($id)->logo);

        $this->postJson("/api/v1/creator/movies/{$id}", ['tagline' => 'Untouched'])->assertOk();
        $this->assertNotNull(Movie::query()->findOrFail($id)->logo);
        $this->postJson("/api/v1/creator/movies/{$id}", ['logo_url' => ''])->assertOk();
        $this->assertNull(Movie::query()->findOrFail($id)->logo);
    }

    public function test_an_emptied_list_is_saved_and_a_missing_one_is_left_alone(): void
    {
        $genre = \App\Models\Genre::query()->create(['name' => 'Drama', 'slug' => 'drama']);
        $id = $this->postJson('/api/v1/creator/movies', ['category_id' => $this->films(), 'title' => 'Genres', 'genres' => [$genre->id]])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/creator/movies/{$id}", ['tagline' => 'Untouched'])->assertOk();
        $this->getJson("/api/v1/creator/movies/{$id}")->assertOk()->assertJsonCount(1, 'data.genres')->assertJsonPath('data.catalog_collection_ids', []);
        $this->postJson("/api/v1/creator/movies/{$id}", ['genres' => ''])->assertOk();
        $this->getJson("/api/v1/creator/movies/{$id}")->assertOk()->assertJsonCount(0, 'data.genres');
    }

    private function films(): int
    {
        return (int) Category::query()->where('slug', 'films')->value('id');
    }

    /** @return array{TVShow, Season, Episode} */
    private function show(): array
    {
        $id = $this->postJson('/api/v1/creator/tv-shows', [
            'title' => 'The Show', 'description' => 'A show.', 'category_id' => Category::query()->where('slug', 'shows')->value('id'),
        ])->assertCreated()->json('data.id');
        $season = Season::query()->create(['tv_show_id' => $id, 'number' => 1, 'title' => 'Season 1']);
        $episode = Episode::query()->create([
            'season_id' => $season->id, 'number' => 1, 'title' => 'One', 'description' => 'First.', 'thumbnail' => 'one.jpg',
            'submitted_by' => $this->creator->id, 'is_active' => false,
        ]);

        return [TVShow::query()->findOrFail($id), $season, $episode];
    }

    private function person(string $type): User
    {
        $user = User::factory()->create();
        CreatorApplication::query()->create([
            'user_id' => $user->id, 'creator_type' => $type, 'display_name' => 'Creator '.$user->id, 'status' => 'approved',
        ]);
        CreatorPermission::query()->updateOrCreate(['user_id' => $user->id], [
            'identity_verified' => true, 'draft_submission_enabled' => true, 'monetization_enabled' => true,
        ]);

        return $user->fresh();
    }
}
