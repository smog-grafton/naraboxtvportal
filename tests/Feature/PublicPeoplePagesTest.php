<?php

namespace Tests\Feature;

use App\Models\Actor;
use App\Models\Category;
use App\Models\MediaLibrary;
use App\Models\Movie;
use App\Models\TVShow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What visitors see of actors and creator channels: published titles only. */
class PublicPeoplePagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader(config('api.header', 'X-API-KEY'), (string) config('api.key'));
    }

    private function category(): int
    {
        return Category::query()->firstOrCreate(['slug' => 'films'], ['name' => 'Films'])->id;
    }

    public function test_actors_are_ranked_and_counted_by_published_titles(): void
    {
        $few = Actor::query()->create(['name' => 'Few Films', 'slug' => 'few-films', 'image' => 'actors/few.jpg']);
        $many = Actor::query()->create(['name' => 'Many Films', 'slug' => 'many-films', 'image' => 'actors/many.jpg']);
        foreach ([['One', true, $many], ['Two', true, $many], ['Three', true, $few], ['Draft', false, $few], ['Draft Two', false, $few]] as [$title, $active, $actor]) {
            $movie = Movie::query()->create(['title' => $title, 'slug' => str($title)->slug(), 'description' => 'A film.', 'release_year' => 2026, 'category_id' => $this->category(), 'is_active' => $active]);
            $actor->movies()->attach($movie->id, ['order' => 1]);
        }

        $this->getJson('/api/v1/actors?trending=1&per_page=5')->assertOk()
            ->assertJsonPath('data.0.name', 'Many Films')->assertJsonPath('data.0.moviesCount', 2)
            ->assertJsonPath('data.1.name', 'Few Films')->assertJsonPath('data.1.moviesCount', 1);
        // A title without a release date must not take the actor's page down.
        $this->getJson('/api/v1/actors/few-films')->assertOk()->assertJsonPath('moviesCount', 1)->assertJsonCount(1, 'movies');
    }

    public function test_a_channel_never_lists_unpublished_titles(): void
    {
        $library = MediaLibrary::query()->create(['name' => 'Test Studio', 'slug' => 'test-studio', 'is_active' => true]);
        foreach ([['Open Series', true], ['Draft Series', false]] as [$title, $active]) {
            TVShow::query()->create(['title' => $title, 'slug' => str($title)->slug(), 'description' => 'A series.', 'release_year' => 2026, 'category_id' => $this->category(), 'media_library_id' => $library->id, 'is_active' => $active]);
        }

        $response = $this->getJson('/api/v1/media-libraries/test-studio')->assertOk();
        $this->assertSame(['Open Series'], array_column($response->json('data.tvShows') ?? $response->json('tvShows'), 'title'));
    }
}
