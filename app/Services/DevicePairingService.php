<?php

namespace App\Services;

use App\Models\TvDevice;
use App\Models\TvDeviceCode;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DevicePairingService
{
    public function __construct(private AccountDeviceService $devices, private DeviceAccessPolicy $policy) {}

    private function enabled(Request $request): void
    {
        $settings = app(DeviceSettings::class)->all();
        if (! $settings['pairing_enabled']) {
            DeviceAccessPolicy::fail('PAIRING_DISABLED', 'Device pairing is temporarily unavailable.', 403);
        }
        if (str_contains((string) $request->header('X-NaraBox-Platform'), 'web') && ! $settings['web_pairing_enabled']) {
            DeviceAccessPolicy::fail('PAIRING_DISABLED', 'Web pairing is unavailable. Use the NaraBox app.', 403);
        }
    }

    public function issue(Request $request): array
    {
        $this->enabled($request);
        $request->validate(['device_id' => 'nullable|string|max:128', 'device_name' => 'nullable|string|max:100', 'platform' => 'nullable|string|max:64', 'app_version' => 'nullable|string|max:64']);
        // An unauthenticated request never edits an already-owned device.
        $device = TvDevice::create($this->devices->metadata($request));
        $secret = Str::random(80);
        do {
            $code = (string) random_int(10000000, 99999999);
        } while (TvDeviceCode::where('user_code', $code)->exists());
        $record = TvDeviceCode::create([
            'tv_device_id' => $device->id, 'user_code' => $code,
            'device_code_hash' => hash('sha256', $secret), 'status' => 'PENDING',
            'expires_at' => now()->addMinutes(max(1, min(30, (int) app(DeviceSettings::class)->get('pairing_expiry_minutes')))),
        ]);
        $path = '/pair/'.$code;
        $uri = app(FrontendUrlService::class)->url($path);
        Log::info('Device pairing requested', ['challenge_id' => $record->id, 'platform' => $device->platform]);

        return ['device_code' => $secret, 'user_code' => $code, 'verification_uri' => app(FrontendUrlService::class)->url('/pair'),
            'verification_path' => '/pair', 'pairing_uri' => $uri, 'pairing_path' => $path, 'qr_payload' => $uri,
            'expires_at' => $record->expires_at->toIso8601String(), 'interval' => 5];
    }

    private function byUserCode(Request $request): TvDeviceCode
    {
        $validated = $request->validate(['user_code' => 'required|string|max:12']);
        $code = strtoupper(preg_replace('/[\s-]/', '', $validated['user_code']));
        if (! preg_match('/^(?:[A-Z0-9]{6}|[0-9]{8})$/', $code)) {
            DeviceAccessPolicy::fail('PAIRING_CODE_INVALID', 'Check the code on the device and try again.', 422);
        }
        $record = TvDeviceCode::where('user_code', $code)->lockForUpdate()->first();
        if (! $record) {
            DeviceAccessPolicy::fail('PAIRING_CODE_INVALID', 'Check the code on the device and try again.', 404);
        }
        $this->assertPending($record);

        return $record;
    }

    private function assertPending(TvDeviceCode $record): void
    {
        if ($record->status === 'CONSUMED' || $record->status === 'APPROVED') {
            DeviceAccessPolicy::fail('PAIRING_ALREADY_USED', 'This code has already been approved. Return to the new device.', 409);
        }
        if ($record->expires_at->isPast() || $record->status === 'EXPIRED') {
            DeviceAccessPolicy::fail('PAIRING_CODE_EXPIRED', 'This code expired. Get a new code on the device.', 410);
        }
        if ($record->status !== 'PENDING') {
            DeviceAccessPolicy::fail('PAIRING_CANCELLED', 'This pairing request was cancelled.', 410);
        }
    }

    public function inspect(Request $request): array
    {
        $this->enabled($request);

        return DB::transaction(function () use ($request) {
            $record = $this->byUserCode($request);

            return ['status' => $record->status, 'expires_at' => $record->expires_at->toIso8601String(),
                'device' => $record->device ? $this->devices->present($record->device) : ['name' => 'NaraBox TV']];
        });
    }

    public function approve(Request $request): array
    {
        $this->enabled($request);

        return DB::transaction(function () use ($request) {
            $user = $request->user();
            if (! $user) {
                DeviceAccessPolicy::fail('AUTH_REQUIRED', 'Sign in to pair this device.', 401);
            }
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $record = $this->byUserCode($request);
            if (! $this->policy->capabilities($user)['pairing_enabled']) {
                DeviceAccessPolicy::fail('DEVICE_NOT_ALLOWED', 'Pairing is unavailable on your current plan.', 403);
            }
            $existing = $record->device ? TvDevice::where('user_id', $user->id)->where('device_identifier', $record->device->device_identifier)->whereNull('revoked_at')->first() : null;
            if (! $existing) {
                $this->devices->assertSlot($user);
            }
            $record->update(['user_id' => $user->id, 'status' => 'APPROVED', 'approved_at' => now(),
                'approved_by_device_id' => $request->attributes->get('device_session')?->tv_device_id]);
            Log::info('Device pairing approved', ['challenge_id' => $record->id, 'user_id' => $user->id]);

            return ['status' => 'APPROVED', 'device' => $record->device ? $this->devices->present($record->device) : null];
        }, 3);
    }

    public function poll(Request $request): array
    {
        $this->enabled($request);
        $request->validate(['device_code' => 'required|string|min:40|max:255']);

        return DB::transaction(function () use ($request) {
            $record = TvDeviceCode::where('device_code_hash', hash('sha256', $request->input('device_code')))->lockForUpdate()->first();
            if (! $record) {
                DeviceAccessPolicy::fail('PAIRING_CODE_INVALID', 'Pairing code is invalid.', 404);
            }
            if ($record->status === 'CONSUMED') {
                DeviceAccessPolicy::fail('PAIRING_ALREADY_USED', 'This pairing request has completed.', 409);
            }
            if ($record->expires_at->isPast()) {
                DeviceAccessPolicy::fail('PAIRING_CODE_EXPIRED', 'Get a new pairing code.', 410);
            }
            if ($record->status === 'CANCELLED') {
                DeviceAccessPolicy::fail('PAIRING_CANCELLED', 'This request was cancelled.', 410);
            }
            if ($record->status === 'PENDING') {
                if ($record->last_polled_at?->gt(now()->subSeconds(5))) {
                    DeviceAccessPolicy::fail('PAIRING_SLOW_DOWN', 'Wait before checking again.', 429, ['interval' => 10]);
                }
                $record->update(['last_polled_at' => now()]);

                return ['status' => 'PENDING', 'expires_at' => $record->expires_at->toIso8601String()];
            }
            $user = $record->user;
            if (! $user) {
                DeviceAccessPolicy::fail('PAIRING_CODE_INVALID', 'This account is unavailable.', 404);
            }
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($response = app(AccountSecurityService::class)->blockingResponse($user)) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException($response);
            }
            if (! $this->policy->capabilities($user)['pairing_enabled']) {
                DeviceAccessPolicy::fail('DEVICE_NOT_ALLOWED', 'Pairing is unavailable on this plan.', 403);
            }
            $metadata = $record->device?->only(['device_identifier', 'name', 'platform', 'device_type', 'app_version', 'meta']) ?? $this->devices->metadata($request);
            $device = $this->devices->register($user, $metadata);
            $session = app(AuthSessionService::class)->issue($user, 'paired', null, $device);
            $record->update(['status' => 'CONSUMED', 'consumed_at' => now(), 'tv_device_id' => $device->id]);
            Log::info('Device pairing completed', ['challenge_id' => $record->id, 'device_id' => $device->id]);

            return array_merge($session, ['status' => 'APPROVED', 'user' => $user, 'device' => $this->devices->present($device)]);
        }, 3);
    }

    public function cancel(Request $request): array
    {
        $request->validate(['device_code' => 'required|string|min:40|max:255']);
        TvDeviceCode::where('device_code_hash', hash('sha256', $request->input('device_code')))
            ->whereIn('status', ['PENDING', 'APPROVED'])->update(['status' => 'CANCELLED']);

        return ['status' => 'CANCELLED'];
    }
}
