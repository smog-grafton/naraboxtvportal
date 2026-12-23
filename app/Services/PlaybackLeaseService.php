<?php

namespace App\Services;

use App\Models\PlaybackSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlaybackLeaseService
{
    public function reserve(Request $request, User $user, int $mediaId, string $mediaType, ?int $episodeId = null, ?string $renewId = null): ?PlaybackSession
    {
        $device = app(AccountDeviceService::class)->current($request, $user);
        if (! $device) {
            return null;
        }
        $cap = app(DeviceAccessPolicy::class)->capabilities($user);

        return DB::transaction(function () use ($device, $user, $cap, $mediaId, $mediaType, $episodeId, $renewId) {
            // All members share one owner lock and stream pool. Device slots
            // are per-account; stream slots belong to the paid subscription.
            User::whereKey($cap['stream_owner_user_id'])->lockForUpdate()->firstOrFail();
            $lease = $renewId ? PlaybackSession::where('session_uuid', $renewId)
                ->where('device_session_id', $device->id)->lockForUpdate()->first() : null;
            // A renewal only needs the lease to still belong to this device. An
            // expired lease (slow network, paused TV, app briefly in the background)
            // is revived below, subject to the same stream-limit check as a new one.
            if ($renewId && ! $lease) {
                DeviceAccessPolicy::fail('PLAYBACK_SESSION_EXPIRED', 'Playback ended on this device. Start it again.', 409);
            }
            $settings = app(DeviceSettings::class)->all();
            $limit = $cap['max_concurrent_streams'];
            $count = PlaybackSession::where('stream_owner_user_id', $cap['stream_owner_user_id'])
                ->whereNull('ended_at')->where('lease_expires_at', '>', now())
                ->where('device_session_id', '!=', $device->id)->distinct()->count('device_session_id');
            if ($settings['enforce_stream_limits'] && $limit !== null && $count >= $limit) {
                \Illuminate\Support\Facades\Log::notice('Stream limit reached', ['user_id' => $user->id, 'limit' => $limit]);
                DeviceAccessPolicy::fail('CONCURRENT_STREAM_LIMIT', "{$cap['plan_name']} supports {$limit} simultaneous streams. Stop playback on another device to continue.", 409, ['limit' => $limit, 'manage_devices' => '/devices']);
            }
            if (! $renewId) {
                PlaybackSession::where('device_session_id', $device->id)->whereNull('ended_at')->whereNotNull('lease_expires_at')->update(['ended_at' => now(), 'lease_expires_at' => now()]);
            }
            $lease ??= new PlaybackSession(['session_uuid' => (string) \Illuminate\Support\Str::uuid(), 'started_at' => now()]);
            $lease->fill(['ended_at' => null, 'user_id' => $user->id, 'device_session_id' => $device->id,
                'stream_owner_user_id' => $cap['stream_owner_user_id'], 'media_id' => $mediaId,
                'media_type' => $mediaType, 'episode_id' => $episodeId,
                'last_ping_at' => now(), 'lease_expires_at' => now()->addSeconds(max(60, (int) $settings['stream_ttl_seconds']))]);
            $lease->save();

            return $lease;
        }, 3);
    }

    public function heartbeat(Request $request, User $user, string $id, bool $end = false): void
    {
        $device = app(AccountDeviceService::class)->current($request, $user);
        $lease = PlaybackSession::where('session_uuid', $id)->where('user_id', $user->id)
            ->where('device_session_id', $device?->id)->whereNotNull('device_session_id')->first();
        if (! $lease) {
            DeviceAccessPolicy::fail('PLAYBACK_SESSION_INVALID', 'Restart playback to continue.', 404);
        }
        if ($end) {
            $lease->update(['ended_at' => now(), 'lease_expires_at' => now()]);

            return;
        }
        if ($lease->ended_at || $lease->lease_expires_at?->isPast()) {
            // Only a newer playback on this same device supersedes a lease. A lease
            // that merely timed out (or was tidied by devices:cleanup) is revived by
            // the reserve() call below if the account still has a free stream.
            $superseded = PlaybackSession::where('device_session_id', $lease->device_session_id)
                ->where('id', '>', $lease->id)
                ->exists();
            if ($superseded) {
                DeviceAccessPolicy::fail('PLAYBACK_SESSION_EXPIRED', 'Playback moved to another title on this device.', 409);
            }
        }
        $media = ($lease->media_type === 'TV_SHOW' ? \App\Models\TVShow::class : \App\Models\Movie::class)::query()->visibleOnCurrentPlatform()->where('is_active', true)->find($lease->media_id);
        if (! $media) {
            DeviceAccessPolicy::fail('CONTENT_UNAVAILABLE', 'This title is unavailable.', 404);
        }
        $access = app(MediaAccessService::class)->evaluate($media, $user);
        if (! $access['has_access']) {
            $lease->update(['ended_at' => now(), 'lease_expires_at' => now()]);
            DeviceAccessPolicy::fail($access['code'], $access['reason'], $access['http_status']);
        }
        // Rechecking under the owner lock also handles plan expiry, downgrade,
        // removed sharing and another device reclaiming an expired slot.
        $this->reserve($request, $user, $lease->media_id, $lease->media_type, $lease->episode_id, $lease->session_uuid);
    }
}
