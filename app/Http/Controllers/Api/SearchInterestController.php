<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Models\TVShow;
use App\Models\VJ;
use App\Services\Search\SearchInterestService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SearchInterestController extends Controller
{
    public function record(Request $request, SearchInterestService $service)
    {
        $input = $request->validate([
            'entity_type' => ['required', Rule::in(['movie', 'tv_show', 'vj'])],
            'entity_id' => ['required', 'integer', 'min:1'],
            'selection_token' => ['required', 'string', 'max:100'],
        ]);
        if (! $service->available() || ! $service->validToken($input['entity_type'], (int) $input['entity_id'], $input['selection_token'])) {
            return response()->noContent();
        }
        $exists = match ($input['entity_type']) {
            'movie' => Movie::query()->where('is_active', true)->publiclyVisible()->visibleOnCurrentPlatform()->whereKey($input['entity_id'])->exists(),
            'tv_show' => TVShow::query()->where('is_active', true)->publiclyVisible()->visibleOnCurrentPlatform()->whereKey($input['entity_id'])->exists(),
            'vj' => VJ::query()->where('is_active', true)->whereKey($input['entity_id'])->exists(),
        };
        if ($exists && $request->ip()) {
            $service->record($input['entity_type'], (int) $input['entity_id'], $request->ip());
        }

        return response()->noContent();
    }

    public function index(SearchInterestService $service)
    {
        if (! $service->available()) return response()->json(['data' => [], 'meta' => ['window' => 'this_week']]);
        $ranked = collect($service->popular());
        if ($ranked->isEmpty()) return response()->json(['data' => [], 'meta' => ['window' => 'this_week']]);
        $movies = Movie::query()->with(['category', 'genres', 'vj.genres', 'mediaLibrary', 'videoSources', 'originCountry', 'productionCompanies', 'catalogCollections'])->where('is_active', true)->publiclyVisible()->visibleOnCurrentPlatform()
            ->whereKey($ranked->where('entity_type', 'movie')->pluck('entity_id'))->get()->keyBy('id');
        $shows = TVShow::query()->with(['category', 'genres', 'vj.genres', 'mediaLibrary', 'originCountry', 'productionCompanies', 'catalogCollections'])->where('is_active', true)->publiclyVisible()->visibleOnCurrentPlatform()
            ->whereKey($ranked->where('entity_type', 'tv_show')->pluck('entity_id'))->get()->keyBy('id');
        $vjs = VJ::query()->where('is_active', true)
            ->whereKey($ranked->where('entity_type', 'vj')->pluck('entity_id'))->get()->keyBy('id');
        $moviePresenter = app(MovieController::class);
        $showPresenter = app(TVShowController::class);
        $assets = app(\App\Services\Storage\LaravelAssetUrlResolver::class);
        app(\App\Services\Catalog\ShowFreshness::class)->prime($shows->keys());
        $items = $ranked->map(function (array $entry) use ($movies, $shows, $vjs, $moviePresenter, $showPresenter, $assets) {
            $id = $entry['entity_id'];
            $item = match ($entry['entity_type']) {
                'movie' => $movies->get($id),
                'tv_show' => $shows->get($id),
                'vj' => $vjs->get($id),
                default => null,
            };
            if (! $item) return null;
            $content = match ($entry['entity_type']) {
                'movie' => $moviePresenter->formatMovieSummary($item),
                'tv_show' => $showPresenter->formatTVShowSummary($item),
                'vj' => ['id' => $item->id, 'name' => $item->name, 'image' => $item->image ? $assets->publicUrl($item->image) : null],
            };

            return ['type' => $entry['entity_type'], 'content' => $content];
        })->filter()->values();

        return response()->json(['data' => $items, 'meta' => ['window' => 'this_week']]);
    }
}
