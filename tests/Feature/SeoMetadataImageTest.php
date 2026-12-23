<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\TVShow;
use App\Models\VJ;
use App\Services\Storage\LaravelAssetUrlResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class SeoMetadataImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $resolver = Mockery::mock(LaravelAssetUrlResolver::class);
        $resolver->shouldReceive('publicUrl')
            ->with('migrated/seo-image.jpg')
            ->andReturn('https://artwork.naraboxtv.com/migrated/seo-image.jpg');
        app()->instance(LaravelAssetUrlResolver::class, $resolver);
    }

    public function test_movie_tv_and_vj_share_pages_use_the_migration_aware_image_url(): void
    {
        $movie = Movie::factory()->create([
            'slug' => 'seo-movie',
            'backdrop' => 'migrated/seo-image.jpg',
            'thumbnail' => null,
        ]);
        $show = TVShow::factory()->create([
            'slug' => 'seo-show',
            'backdrop' => 'migrated/seo-image.jpg',
            'thumbnail' => null,
        ]);
        $vj = VJ::factory()->create([
            'slug' => 'seo-vj',
            'banner' => 'migrated/seo-image.jpg',
            'image' => null,
        ]);

        foreach ([
            "/movies/{$movie->slug}",
            "/tv-shows/{$show->slug}",
            "/vjs/{$vj->slug}",
        ] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertSee('https://artwork.naraboxtv.com/migrated/seo-image.jpg', false);
        }
    }
}
