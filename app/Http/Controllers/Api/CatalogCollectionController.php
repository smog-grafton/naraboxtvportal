<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CatalogCollection;
use App\Services\CatalogVisibilityService;
use Illuminate\Http\JsonResponse;

class CatalogCollectionController extends Controller
{
    public function index(CatalogVisibilityService $visibility): JsonResponse
    {
        $platform = $visibility->platform();
        $platform = $platform === 'nextjs_web' ? 'web' : $platform;

        $collections = CatalogCollection::query()
            ->where('is_active', true)
            ->where(function ($query) use ($platform): void {
                $query->whereNull('platform_visibility')
                    ->orWhereJsonContains('platform_visibility', $platform);
            })
            ->when($visibility->isRestrictedIos(), function ($query): void {
                $query->where(function ($visibleCollections): void {
                    $visibleCollections
                        ->whereHas('movies', fn ($movies) => $movies->visibleOnCurrentPlatform())
                        ->orWhereHas('tvShows', fn ($shows) => $shows->visibleOnCurrentPlatform());
                });
            })
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'description', 'image', 'sort_order'])
            ->map(fn (CatalogCollection $collection): array => [
                'id' => $collection->id,
                'name' => $collection->name,
                'slug' => $collection->slug,
                'description' => $collection->description,
                'image' => app(\App\Services\Storage\LaravelAssetUrlResolver::class)->publicUrl($collection->image),
                'sort_order' => $collection->sort_order,
            ]);

        return response()->json(['data' => $collections]);
    }
}
