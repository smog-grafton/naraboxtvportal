<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Models\TVShow;
use App\Models\User;
use App\Services\RecommendationService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RecommendationController extends Controller
{
    public function __invoke(Request $request, RecommendationService $recommendations)
    {
        $validated = $request->validate([
            'type' => ['sometimes', Rule::in(RecommendationService::TYPES)],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'discovery' => ['sometimes', 'boolean'],
        ]);
        /** @var User|null $user */
        $user = $request->user('sanctum') ?? $request->user();
        $type = $validated['type'] ?? 'mixed';
        $limit = (int) ($validated['limit'] ?? 12);
        $discovery = (bool) ($validated['discovery'] ?? false);
        $items = $recommendations->forUser($user, $type, $limit, $discovery);
        $signals = $discovery ? $recommendations->discoverySignals($user) : null;
        $movieController = app(MovieController::class);
        $showController = app(TVShowController::class);
        $displayName = $recommendations->displayName($user);
        app(\App\Services\Catalog\ShowFreshness::class)->prime($items->filter(fn ($item) => $item instanceof TVShow)->pluck('id'));

        return response()
            ->json([
                'data' => $items->map(function (Movie|TVShow $item) use ($movieController, $showController): array {
                    $payload = $item instanceof Movie
                        ? $movieController->formatMovieSummary($item)
                        : $showController->formatTVShowSummary($item);
                    $payload['recommendation_reason'] = $item->recommendation_reason ?? 'Popular on NaraBox TV';

                    return $payload;
                })->values(),
                'meta' => [
                    'type' => $type,
                    'personalized' => $signals['personalized'] ?? ($user !== null),
                    'favorite_vjs' => $signals['favorite_vjs'] ?? [],
                    'title' => $displayName ? "Recommended for {$displayName}" : 'Recommended for You',
                    'cache_ttl_seconds' => 1_800,
                ],
            ])
            // A personalised response must never be shared by a CDN or browser
            // cache with another account.
            ->header('Cache-Control', $user ? 'private, max-age=300' : 'public, max-age=300, stale-while-revalidate=900');
    }
}
