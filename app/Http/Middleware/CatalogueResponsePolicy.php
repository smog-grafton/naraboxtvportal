<?php

namespace App\Http\Middleware;

use App\Services\CatalogVisibilityService;
use Closure;
use Illuminate\Http\Request;

class CatalogueResponsePolicy
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        if ($request->isMethod('GET') && $request->is('api/v1/*')) {
            $visibility = app(CatalogVisibilityService::class);
            $response->headers->set('X-NaraBox-Catalog', $visibility->cacheDimension());
            $response->headers->set('X-NaraBox-Catalog-Restricted', $visibility->isRestrictedIos() ? '1' : '0');
            $response->setVary('X-NaraBox-Platform', false);
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
