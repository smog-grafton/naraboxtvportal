<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\HeroFeedService;
use App\Models\Movie;
use App\Models\TVShow;
use App\Services\Media\PlaybackUrlResolver;

/**
 * @group Hero
 *
 * Homepage carousel: curated movie and TV show slides (featured for three days),
 * topped up with the newest and trending titles.
 */
class HeroController extends Controller
{
    /**
     * Get hero slides for homepage
     */
    public function index()
    {
        $with = ['genres', 'vj', 'mediaLibrary', 'category', 'originCountry', 'productionCompanies', 'catalogCollections'];

        // Live curated slides (movies and real TV shows) first; expired or
        // missing slides are replaced by the newest and trending titles.
        $entries = app(HeroFeedService::class)->entries(HeroFeedService::SIZE, $with);
        $freshness = app(\App\Services\Catalog\ShowFreshness::class);
        $freshness->prime($entries->filter(fn (array $entry) => $entry['content'] instanceof TVShow)->map(fn (array $entry) => $entry['content']->id));
        $slides = $entries
            ->map(function (array $entry) use ($freshness) {
                $media = $entry['content'];
                $slide = $entry['slide'];
                $isSeries = $media instanceof TVShow;

                // Helper to get full URL for images
                $getImageUrl = function ($path) {
                    if (empty($path)) {
                        return null;
                    }
                    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                        return $path;
                    }

                    return app(\App\Services\Storage\LaravelAssetUrlResolver::class)->publicUrl($path);
                };

                return array_merge([
                    'slide_id' => $slide?->id,
                    'hero_source' => $entry['source'],
                    'featured_until' => $slide?->expires_at?->toIso8601String(),
                    'id' => $media->id,
                    'media_id' => $media->id,
                    'slug' => $media->slug,
                    'media_slug' => $media->slug,
                    'title' => $media->title,
                    'description' => $media->description,
                    'thumbnail' => $getImageUrl($media->thumbnail),
                    'backdrop' => $getImageUrl($media->backdrop),
                    'rating' => (float) $media->rating,
                    'releaseDate' => $media->release_date?->format('Y-m-d'),
                    'category' => $media->category?->name,
                    'mediaType' => $isSeries ? 'TV_SHOW' : 'MOVIE',
                    'media_type' => $isSeries ? 'TV_SHOW' : 'MOVIE',
                    'vj' => $media->vj?->name,
                    'creator' => $this->formatCreator($media),
                    'genre' => $media->genres->pluck('name')->toArray(),
                    'trendingScore' => $media->trending_score,
                    'accessType' => $media->access_type,
                    'videoUrl' => $isSeries ? null : app(PlaybackUrlResolver::class)->resolve(app(\App\Support\LegacyCdnUrlResolver::class)->resolve($media->video_url)),
                    'priceRent' => $media->price_rent ? (int) $media->price_rent : null,
                    'priceBuy' => $media->price_buy ? (int) $media->price_buy : null,
                    'freshness' => $isSeries ? $freshness->for((int) $media->id) : null,
                ], app(\App\Services\CatalogMetadataPresenter::class)->for($media));
            })
            ->filter()
            ->values();

        return response()->json([
            'data' => $slides,
        ]);
    }

    private function formatCreator(Movie|TVShow $movie): ?array
    {
        $getImageUrl = function ($path) {
            if (empty($path)) {
                return null;
            }
            if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                return $path;
            }

            return app(\App\Services\Storage\LaravelAssetUrlResolver::class)->publicUrl($path);
        };
        if ($movie->mediaLibrary) {
            return [
                'type' => 'media_library',
                'name' => $movie->mediaLibrary->name,
                'slug' => $movie->mediaLibrary->slug,
                'isVerified' => (bool) $movie->mediaLibrary->is_verified,
                'image' => $getImageUrl($movie->mediaLibrary->image),
            ];
        }
        if ($movie->vj) {
            return [
                'type' => 'vj',
                'name' => $movie->vj->name,
                'slug' => $movie->vj->slug,
                'isVerified' => (bool) $movie->vj->is_verified,
                'image' => $getImageUrl($movie->vj->image),
            ];
        }

        return null;
    }
}
