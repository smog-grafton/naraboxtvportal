<?php

namespace App\Http\Middleware;

use App\Services\AccountDeviceService;
use App\Services\AuthSessionService;
use App\Services\DeviceAccessPolicy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class TrackDeviceSession
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->bearerToken() && ! $request->is('api/v1/auth/refresh')) {
            $user = Auth::guard('sanctum')->user();
            if ($user) {
                $token = $user->currentAccessToken();
                if ($token && $token->abilities === [AuthSessionService::REFRESH_ABILITY]) {
                    DeviceAccessPolicy::fail('AUTH_REQUIRED', 'Use your access session to continue.', 401);
                }
                app(AccountDeviceService::class)->current($request, $user);
            }
        }

        return $next($request);
    }
}
