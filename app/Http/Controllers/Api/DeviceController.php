<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TvDevice;
use App\Services\AccountDeviceService;
use App\Services\DeviceAccessPolicy;
use App\Services\DeviceSettings;
use Illuminate\Http\Request;

class DeviceController extends Controller
{
    public function settings()
    {
        return response()->json(['data' => app(DeviceSettings::class)->all()]);
    }

    public function index(Request $request, AccountDeviceService $service)
    {
        $current = $service->current($request, $request->user());
        $devices = TvDevice::where('user_id', $request->user()->id)->whereNull('revoked_at')->latest('last_seen_at')->get();

        return response()->json(['data' => [
            'devices' => $devices->map(fn ($device) => $service->present($device, $current?->tv_device_id)),
            'capabilities' => collect(app(DeviceAccessPolicy::class)->capabilities($request->user()))->except('stream_owner_user_id'),
            'settings' => app(DeviceSettings::class)->all(),
        ]]);
    }

    public function rename(Request $request, int $id)
    {
        $this->ensureManagementEnabled();
        $data = $request->validate(['name' => 'required|string|max:100']);
        $device = TvDevice::where('user_id', $request->user()->id)->findOrFail($id);
        $device->update(['name' => $data['name'], 'meta' => array_merge($device->meta ?? [], ['custom_name' => true])]);

        return response()->json(['message' => 'Device renamed.']);
    }

    public function revoke(Request $request, int $id, AccountDeviceService $service)
    {
        $this->ensureManagementEnabled();
        $service->revoke(TvDevice::where('user_id', $request->user()->id)->findOrFail($id));

        return response()->json(['message' => 'Device signed out.']);
    }

    public function revokeOthers(Request $request, AccountDeviceService $service)
    {
        $this->ensureManagementEnabled();

        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $service) {
            \App\Models\User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $current = $service->current($request, $request->user());
            if (! $current) {
                DeviceAccessPolicy::fail('SESSION_EXPIRED', 'Sign in again before managing devices.', 401);
            }
            foreach (TvDevice::where('user_id', $request->user()->id)->whereKeyNot($current->tv_device_id)->whereNull('revoked_at')->get() as $device) {
                $service->revoke($device);
            }
            // Include token families that have not contacted the import middleware yet.
            $auth = app(\App\Services\AuthSessionService::class);
            foreach ($request->user()->tokens()->get() as $token) {
                $parts = $auth->parseName($token->name);
                if (($parts && $parts['session_id'] === $current->id) || $token->id === $current->legacy_token_id) {
                    continue;
                }
                $token->delete();
            }

            return response()->json(['message' => 'Other devices signed out.']);
        }, 3);
    }

    private function ensureManagementEnabled(): void
    {
        if (! app(DeviceSettings::class)->get('device_management_enabled')) {
            DeviceAccessPolicy::fail('DEVICE_MANAGEMENT_DISABLED', 'Device management is temporarily unavailable.', 403);
        }
    }
}
