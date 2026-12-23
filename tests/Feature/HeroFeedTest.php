<?php

namespace Tests\Feature;

use App\Models\HeroSlide;
use App\Models\Movie;
use App\Models\TVShow;
use App\Models\VJ;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Uses the existing dedicated test schema; never migrates or truncates it. */
class HeroFeedTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);
        HeroSlide::query()->delete();
    }

    public function test_a_new_slide_is_featured_for_three_days(): void
    {
        $this->travelTo(now()->startOfMinute());
        $slide = HeroSlide::query()->create(['media_id' => Movie::factory()->create()->id, 'order' => 0, 'is_active' => true]);

        $this->assertTrue($slide->expires_at->equalTo(now()->addDays(3)));
        $this->assertFalse($slide->isExpired());
        $this->travel(3)->days();
        $this->travel(1)->minutes();
        $this->assertTrue($slide->fresh()->isExpired());
        $this->assertSame(0, HeroSlide::query()->live()->count());
    }

    public function test_tv_shows_are_featured_on_every_platform_with_their_own_identity(): void
    {
        $vj = VJ::factory()->create(['name' => 'VJ Junior']);
        $show = TVShow::factory()->create(['title' => 'Hero Series Show', 'vj_id' => $vj->id]);
        $movie = Movie::factory()->create(['title' => 'Hero Feature Movie']);
        HeroSlide::query()->create(['tv_show_id' => $show->id, 'order' => 0, 'is_active' => true]);
        HeroSlide::query()->create(['media_id' => $movie->id, 'order' => 1, 'is_active' => true]);

        $tv = $this->getJson('/api/v1/tv/home')->assertOk();
        $this->assertSame('tv_show', $tv->json('data.hero.0.type'));
        $this->assertSame($show->id, $tv->json('data.hero.0.entity_id'));
        $this->assertSame('Featured', $tv->json('data.hero.0.badge'));
        $this->assertSame('curated', $tv->json('data.hero.0.hero_source'));
        $this->assertSame('VJ Junior', $tv->json('data.hero.0.vj_name'));
        $this->assertSame($movie->id, $tv->json('data.hero.1.entity_id'));

        $web = $this->getJson('/api/v1/hero')->assertOk();
        $this->assertSame($show->id, $web->json('data.0.id'));
        $this->assertSame('TV_SHOW', $web->json('data.0.mediaType'));
        $this->assertSame('curated', $web->json('data.0.hero_source'));
        $this->assertSame($movie->id, $web->json('data.1.id'));
        $this->assertSame('MOVIE', $web->json('data.1.mediaType'));
    }

    public function test_a_series_picked_through_its_movie_mirror_opens_the_real_show(): void
    {
        $show = TVShow::factory()->create(['title' => 'Mirror Series', 'slug' => 'mirror-series-hero']);
        $mirror = Movie::factory()->create(['title' => 'Mirror Series', 'slug' => 'mirror-series-hero', 'media_type' => 'SERIES']);
        HeroSlide::query()->create(['media_id' => $mirror->id, 'order' => 0, 'is_active' => true]);

        $tv = $this->getJson('/api/v1/tv/home')->assertOk();
        $this->assertSame('tv_show', $tv->json('data.hero.0.type'));
        $this->assertSame($show->id, $tv->json('data.hero.0.entity_id'));
        $this->assertSame('/shows/'.$show->id, $tv->json('data.hero.0.route'));
    }

    public function test_expired_slides_give_way_to_the_latest_and_trending_titles(): void
    {
        $stale = Movie::factory()->create(['title' => 'Stale Hero Movie', 'trending_score' => 0, 'created_at' => now()->subYears(5)]);
        HeroSlide::query()->create(['media_id' => $stale->id, 'order' => 0, 'is_active' => true, 'expires_at' => now()->subMinute()]);
        $newest = TVShow::factory()->create(['title' => 'Brand New Hero Show', 'trending_score' => 0, 'created_at' => now()->addMinute()]);
        $hottest = Movie::factory()->create(['title' => 'Hottest Hero Movie', 'trending_score' => 999999999, 'created_at' => now()->subYears(4)]);
        $noArt = Movie::factory()->create(['title' => 'No Backdrop Movie', 'backdrop' => null, 'trending_score' => 999999999 + 1, 'created_at' => now()->addMinutes(2)]);

        $hero = collect($this->getJson('/api/v1/tv/home')->assertOk()->json('data.hero'));

        $this->assertLessThanOrEqual(8, $hero->count());
        // The expired slide's title may still return as latest/trending, never as curated.
        $this->assertNotSame($stale->id, $hero[0]['entity_id']);
        $this->assertNotContains($noArt->id, $hero->where('type', 'movie')->pluck('entity_id')->all());
        $this->assertSame(['tv_show', $newest->id, 'latest', 'New on NaraBox'], [$hero[0]['type'], $hero[0]['entity_id'], $hero[0]['hero_source'], $hero[0]['badge']]);
        $this->assertSame(['movie', $hottest->id, 'trending', 'Trending Now'], [$hero[1]['type'], $hero[1]['entity_id'], $hero[1]['hero_source'], $hero[1]['badge']]);
        $this->assertSame([], $hero->where('hero_source', 'curated')->all());
    }

    public function test_one_translation_of_a_film_fills_the_hero(): void
    {
        $first = Movie::factory()->create(['title' => 'Twin Film - VJ Junior', 'trending_score' => 999999990, 'created_at' => now()->subYears(6)]);
        $second = Movie::factory()->create(['title' => 'Twin Film - VJ Ice P', 'trending_score' => 999999980, 'created_at' => now()->subYears(6)]);

        $ids = collect($this->getJson('/api/v1/tv/home')->assertOk()->json('data.hero'))->where('type', 'movie')->pluck('entity_id');

        $this->assertCount(1, array_intersect([$first->id, $second->id], $ids->all()));
    }
}
