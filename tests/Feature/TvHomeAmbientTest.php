<?php

namespace Tests\Feature;

use App\Models\CatalogPlatformPolicy;
use App\Models\HeroSlide;
use App\Models\MediaLibrary;
use App\Models\Movie;
use App\Models\TVShow;
use App\Models\VJ;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Uses the existing dedicated test schema; never migrates or truncates it. */
class TvHomeAmbientTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);
    }

    public function test_public_rails_and_hero_exclude_unavailable_media_and_expose_verified_vjs(): void
    {
        $vj = VJ::factory()->create(['name' => 'VJ Mark']);
        $library = MediaLibrary::query()->create(['name' => 'Studio Attribution']);
        $movie = Movie::factory()->create(['title' => 'Published Movie', 'vj_id' => $vj->id, 'is_free' => true, 'trending_score' => 500]);
        $studioMovie = Movie::factory()->create(['title' => 'Studio Movie', 'vj_id' => null, 'media_library_id' => $library->id, 'trending_score' => 100]);
        Movie::factory()->create(['title' => 'Inactive Movie', 'vj_id' => $vj->id, 'is_free' => true, 'is_active' => false, 'trending_score' => 999]);
        $show = TVShow::factory()->create(['title' => 'Published Show', 'vj_id' => $vj->id, 'is_free' => true, 'trending_score' => 500]);
        $removedShow = TVShow::factory()->create(['title' => 'Removed Show', 'vj_id' => $vj->id, 'is_free' => true, 'content_status' => 'dmca_removed', 'trending_score' => 999]);
        for ($i = 0; $i < 8; $i++) {
            $removed = Movie::factory()->create(['title' => "Removed {$i}", 'vj_id' => $vj->id, 'is_free' => true, 'content_status' => 'dmca_removed', 'trending_score' => 999]);
            HeroSlide::query()->create(['media_id' => $removed->id, 'order' => $i, 'is_active' => true]);
        }
        HeroSlide::query()->create(['media_id' => $movie->id, 'order' => 9, 'is_active' => true]);

        $response = $this->getJson('/api/v1/tv/home')->assertOk()
            ->assertJsonPath('data.meta.ambient_published_rails', true)
            ->assertJsonPath('data.hero.0.entity_id', $movie->id)
            ->assertJsonPath('data.hero.0.vj_id', $vj->id)
            ->assertJsonPath('data.hero.0.vj_name', 'VJ Mark');
        $rails = collect($response->json('data.rails'))->keyBy('id');
        foreach (['trending-movies', 'series-spotlight', 'vj-dub-highlights', 'free-to-watch'] as $id) {
            $this->assertNotContains('Removed', collect($rails[$id]['items'])->pluck('title')->map(fn ($title) => str_starts_with($title, 'Removed') ? 'Removed' : $title)->all());
            $this->assertNotContains('Inactive Movie', collect($rails[$id]['items'])->pluck('title')->all());
        }
        $this->assertContains($show->id, collect($rails['series-spotlight']['items'])->pluck('entity_id')->all());
        $this->assertNotContains($removedShow->id, collect($rails['series-spotlight']['items'])->pluck('entity_id')->all());
        $studio = collect($rails['trending-movies']['items'])->firstWhere('entity_id', $studioMovie->id);
        $this->assertSame('Studio Attribution', $studio['subtitle']);
        $this->assertNull($studio['vj_name']);
        $this->assertNull($studio['vj_id']);
        $showCard = collect($rails['series-spotlight']['items'])->firstWhere('entity_id', $show->id);
        $this->assertSame('VJ Mark', $showCard['vj_name']);
        $this->assertTrue($showCard['access']['is_free']);
    }

    public function test_platform_restrictions_apply_before_the_hero_limit_and_across_public_rails(): void
    {
        CatalogPlatformPolicy::query()->updateOrCreate(['platform' => 'ios'], [
            'mode' => CatalogPlatformPolicy::MODE_RESTRICTED_LOCAL,
            'restrict_to_uganda' => true,
            'allowed_country_codes' => ['UG'],
        ]);
        $vj = VJ::factory()->create();
        $local = Movie::factory()->create(['title' => 'Local TV Title', 'country' => 'Uganda', 'vj_id' => $vj->id, 'is_free' => true]);
        $foreign = Movie::factory()->create(['title' => 'Foreign TV Title', 'country' => 'United States', 'vj_id' => $vj->id, 'is_free' => true]);
        HeroSlide::query()->create(['media_id' => $foreign->id, 'order' => 0, 'is_active' => true]);
        HeroSlide::query()->create(['media_id' => $local->id, 'order' => 1, 'is_active' => true]);

        $response = $this->withHeader('X-NaraBox-Platform', 'ios')->getJson('/api/v1/tv/home')->assertOk();
        $hero = collect($response->json('data.hero'));
        $this->assertSame($local->id, $hero[0]['entity_id']);
        $this->assertNotContains('Foreign TV Title', $hero->pluck('title')->all());
        foreach ($response->json('data.rails') as $rail) {
            $this->assertNotContains('Foreign TV Title', collect($rail['items'])->pluck('title')->all());
        }
    }
}
