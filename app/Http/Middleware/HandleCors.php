<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HandleCors
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Handle preflight OPTIONS request
        if ($request->getMethod() === 'OPTIONS') {
            $origin = $request->headers->get('Origin');
            $allowedOrigins = config('cors.allowed_origins', []);
            $allowedOriginPatterns = config('cors.allowed_origins_patterns', []);

            $isAllowed = false;
            if ($origin) {
                $isAllowed = in_array($origin, $allowedOrigins, true)
                    || collect($allowedOriginPatterns)->contains(fn (string $pattern): bool => preg_match($pattern, $origin) === 1);
            }

            return response('', 200)
                ->header('Access-Control-Allow-Origin', $isAllowed || ! $origin ? ($origin ?: '*') : '*')
                ->header('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS, PATCH')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With, Accept, Origin, X-API-KEY, X-Api-Key, X-NBX-Device-ID, X-NaraBox-Platform, X-NaraBox-Version, X-NaraBox-Device, X-NaraBox-Build, X-NBX-Device-Name, X-NBX-Device-Model, X-NBX-OS-Version, X-NBX-Manufacturer, Idempotency-Key, X-NaraBox-IOTec-Token')
                ->header('Access-Control-Allow-Credentials', 'true')
                ->header('Access-Control-Max-Age', '86400');
        }

        $response = $next($request);

        // Add CORS headers to the response
        $origin = $request->headers->get('Origin');

        // Check if origin is allowed
        $allowedOrigins = config('cors.allowed_origins', []);
        $allowedOriginPatterns = config('cors.allowed_origins_patterns', []);

        // Check if origin matches pattern
        $isAllowed = false;
        if ($origin) {
            $isAllowed = in_array($origin, $allowedOrigins, true)
                || collect($allowedOriginPatterns)->contains(fn (string $pattern): bool => preg_match($pattern, $origin) === 1);
        }

        if ($isAllowed || ! $origin) {
            $response->headers->set('Access-Control-Allow-Origin', $origin ?: '*');
            $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS, PATCH');
            $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With, Accept, Origin, X-API-KEY, X-Api-Key, X-NBX-Device-ID, X-NaraBox-Platform, X-NaraBox-Version, X-NaraBox-Device, X-NaraBox-Build, X-NBX-Device-Name, X-NBX-Device-Model, X-NBX-OS-Version, X-NBX-Manufacturer, Idempotency-Key, X-NaraBox-IOTec-Token');
            $response->headers->set('Access-Control-Allow-Credentials', 'true');
            $response->headers->set('Access-Control-Expose-Headers', 'Retry-After');
        }

        return $response;
    }
}
