<?php

namespace App\Services;

use App\Models\DeviceSession;
use App\Models\PlaybackSession;
use App\Models\TvDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AccountDeviceService
{
    public function metadata(Request $request): array
    {
        $platform = substr((string) ($request->input('platform') ?? $request->header('X-NaraBox-Platform', 'unknown')), 0, 64);
        $name = $request->input('device_name') ?? $request->header('X-NBX-Device-Name');

        return [
            'device_identifier' => substr((string) ($request->header('X-NBX-Device-ID') ?? $request->input('device_id') ?? $request->header('X-TV-Device-ID') ?? Str::uuid()), 0, 128),
            'name' => substr((string) ($name ?: match (true) {
                str_contains($platform, 'tv') => 'NaraBox TV',
                str_contains($platform, 'web') => 'Web browser',
                $platform === 'ios' => 'iPhone or iPad',
                str_contains($platform, 'android') => 'Android device',
                default => 'NaraBox device',
            }), 0, 100),
            'platform' => $platform,
            'device_type' => match (true) {
                str_contains($platform, 'apple') && str_contains($platform, 'tv') => 'smart_tv',
                str_contains($platform, 'tv') => 'android_tv',
                str_contains($platform, 'web') => 'web',
                $platform === 'ios' => 'ios_phone',
                str_contains($platform, 'android') => 'android_phone',
                default => 'unknown',
            },
            'app_version' => substr((string) ($request->input('app_version') ?? $request->header('X-NaraBox-Version', '')), 0, 64),
            'meta' => array_filter([
                'model' => substr((string) $request->header('X-NBX-Device-Model', ''), 0, 100),
                'os_version' => substr((string) $request->header('X-NBX-OS-Version', ''), 0, 64),
                'manufacturer' => substr((string) $request->header('X-NBX-Manufacturer', ''), 0, 100),
            ]),
        ];
    }

    /** Caller holds the user row lock so concurrent logins cannot overfill slots. */
    public function register(User $user, array $metadata, bool $legacy = false): TvDevice
    {
        $device = TvDevice::where('user_id', $user->id)->where('device_identifier', $metadata['device_identifier'])->first();
        if (! $legacy && (! $device || $device->revoked_at)) {
            $this->assertSlot($user);
        }
        if ($device) {
            $metadata['meta'] = array_merge($device->meta ?? [], $metadata['meta'] ?? []);
            if ($device->meta['custom_name'] ?? false) {
                $metadata['name'] = $device->name;
            }
        }
        $device ??= new TvDevice(['user_id' => $user->id, 'device_identifier' => $metadata['device_identifier']]);
        $device->fill(collect($metadata)->except('device_identifier')->all());
        $device->forceFill(['revoked_at' => null, 'activated_at' => $device->activated_at ?? now(), 'last_seen_at' => now()])->save();

        if ($device->wasRecentlyCreated) {
            \Illuminate\Support\Facades\Log::info('Account device registered', ['device_id' => $device->id, 'user_id' => $user->id, 'platform' => $device->platform, 'imported' => $legacy]);
        }

        return $device;
    }

    public function assertSlot(User $user): void
    {
        if (! app(DeviceSettings::class)->get('enforce_device_limits')) {
            return;
        }
        $cap = app(DeviceAccessPolicy::class)->capabilities($user);
        $limit = $cap['max_linked_devices'];
        if ($limit !== null && TvDevice::where('user_id', $user->id)->whereNull('revoked_at')->count() >= $limit) {
            \Illuminate\Support\Facades\Log::notice('Account device limit reached', ['user_id' => $user->id, 'limit' => $limit]);
            DeviceAccessPolicy::fail('DEVICE_LIMIT_REACHED', "{$cap['plan_name']} supports {$limit} devices. Remove a device to add another.", 409, ['limit' => $limit, 'manage_devices' => '/devices']);
        }
    }

    /** Import an existing token family without revoking it or enforcing new limits. */
    public function current(Request $request, User $user): ?DeviceSession
    {
        $token = $user->currentAccessToken();
        if (! $token instanceof PersonalAccessToken || ! $token->exists) {
            return null;
        }
        $parts = app(AuthSessionService::class)->parseName($token->name);
        if ($parts && $parts['kind'] === 'refresh') {
            return null;
        }
        $session = $parts ? DeviceSession::find($parts['session_id']) : DeviceSession::where('legacy_token_id', $token->id)->first();
        if (! $session) {
            $session = DB::transaction(function () use ($request, $user, $token, $parts) {
                User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $existing = $parts ? DeviceSession::find($parts['session_id']) : DeviceSession::where('legacy_token_id', $token->id)->first();
                if ($existing) {
                    return $existing;
                }
                $metadata = $this->metadata($request);
                if (! $request->header('X-NBX-Device-ID') && ! $request->header('X-TV-Device-ID')) {
                    $metadata['device_identifier'] = 'session-'.($parts['session_id'] ?? $token->id);
                }
                // An old token must never resurrect a device the owner revoked.
                $revoked = TvDevice::where('user_id', $user->id)->where('device_identifier', $metadata['device_identifier'])->whereNotNull('revoked_at')->exists();
                if ($revoked) {
                    DeviceAccessPolicy::fail('DEVICE_REVOKED', 'This device was signed out. Sign in again to reconnect.', 401);
                }
                $device = $this->register($user, $metadata, true);

                return DeviceSession::create([
                    'id' => $parts['session_id'] ?? (string) Str::uuid(), 'user_id' => $user->id,
                    'tv_device_id' => $device->id, 'legacy_token_id' => $parts ? null : $token->id,
                    'issued_at' => $token->created_at, 'last_seen_at' => now(),
                ]);
            }, 3);
        }
        if ($session->revoked_at || $session->device?->revoked_at || $session->user_id !== $user->id) {
            DeviceAccessPolicy::fail('DEVICE_REVOKED', 'This device was signed out. Sign in again to reconnect.', 401);
        }
        if (! $session->last_seen_at || $session->last_seen_at->lt(now()->subMinute())) {
            $session->update(['last_seen_at' => now()]);
            $session->device?->update(['last_seen_at' => now()]);
        }
        $request->attributes->set('device_session', $session);

        return $session;
    }

    public function revoke(TvDevice $device): void
    {
        DB::transaction(function () use ($device) {
            User::whereKey($device->user_id)->lockForUpdate()->firstOrFail();
            foreach (DeviceSession::where('tv_device_id', $device->id)->get() as $session) {
                app(AuthSessionService::class)->deleteSessionTokens($device->user, $session->id);
                if ($session->legacy_token_id) {
                    $device->user->tokens()->whereKey($session->legacy_token_id)->delete();
                }
                $session->update(['revoked_at' => now()]);
                PlaybackSession::where('device_session_id', $session->id)->update(['ended_at' => now(), 'lease_expires_at' => now()]);
            }
            \App\Models\TvDeviceCode::where('approved_by_device_id', $device->id)->where('status', 'APPROVED')->update(['status' => 'CANCELLED']);
            $device->update(['revoked_at' => now()]);
        }, 3);
    }

    public function present(TvDevice $device, ?int $currentId = null): array
    {
        return [
            'id' => $device->id, 'name' => $device->name ?: 'NaraBox device',
            'platform' => $device->platform, 'device_type' => $device->device_type,
            'app_version' => $device->app_version, 'model' => $device->meta['model'] ?? null,
            'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            'paired_at' => $device->activated_at?->toIso8601String(), 'is_current' => $device->id === $currentId,
        ];
    }
}
