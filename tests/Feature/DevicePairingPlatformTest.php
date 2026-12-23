<?php

namespace Tests\Feature;

use App\Models\DeviceSession;
use App\Models\Movie;
use App\Models\SubscriptionGroupMember;
use App\Models\SubscriptionPlan;
use App\Models\TvDevice;
use App\Models\TvDeviceCode;
use App\Models\User;
use App\Models\UserPurchase;
use App\Models\UserRental;
use App\Models\UserSubscription;
use App\Services\AccountDeviceService;
use App\Services\AuthSessionService;
use App\Services\DeviceAccessPolicy;
use App\Services\DeviceSettings;
use App\Services\MediaAccessService;
use App\Services\PlaybackLeaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class DevicePairingPlatformTest extends TestCase
{
    use RefreshDatabase;

    private function api(string $method, string $path, array $data = [], ?string $token = null, string $installation = 'test-phone')
    {
        app('auth')->forgetGuards();
        $this->flushHeaders();

        return $this->withHeaders(array_filter([
            'X-API-KEY' => (string) config('api.key'),
            'X-NBX-Device-ID' => $installation,
            'X-NaraBox-Platform' => 'android',
            'Authorization' => $token ? 'Bearer '.$token : null,
        ]))->json($method, '/api/v1'.$path, $data);
    }

    private function deviceSession(User $user, string $installation = 'phone'): array
    {
        $request = Request::create('/');
        $request->headers->set('X-NBX-Device-ID', $installation);
        $request->headers->set('X-NaraBox-Platform', 'android');

        return DB::transaction(function () use ($user, $request) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $device = app(AccountDeviceService::class)->register($user, app(AccountDeviceService::class)->metadata($request));

            return app(AuthSessionService::class)->issue($user, 'test', null, $device);
        });
    }

    private function requestFor(array $session): Request
    {
        $token = PersonalAccessToken::findToken($session['token']);
        $user = $token->tokenable->withAccessToken($token);
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function challenge(string $installation = 'living-room'): array
    {
        return $this->api('POST', '/tv/auth/device-code', ['device_name' => 'Living Room TV', 'platform' => 'android-tv'], null, $installation)
            ->assertOk()->json('data');
    }

    private function paired(User $user, array $approver, string $installation = 'living-room'): array
    {
        $challenge = $this->challenge($installation);
        $this->api('POST', '/tv/auth/device-code/activate', ['user_code' => $challenge['user_code']], $approver['token'])->assertOk();

        return $this->api('POST', '/tv/auth/device-code/poll', ['device_code' => $challenge['device_code']], null, $installation)
            ->assertOk()->assertJsonPath('data.user.id', $user->id)->json('data');
    }

    private function subscription(User $user, array $features = []): UserSubscription
    {
        $plan = SubscriptionPlan::create(array_merge([
            'name' => 'Test Monthly', 'slug' => (string) Str::uuid(), 'duration_days' => 30,
            'price' => 8500, 'is_active' => true, 'max_linked_devices' => 4,
            'max_concurrent_streams' => 1, 'subscription_sharing_enabled' => true, 'max_shared_members' => 1,
        ], $features));

        return UserSubscription::create(['user_id' => $user->id, 'subscription_plan_id' => $plan->id, 'started_at' => now()->subMinute(), 'expires_at' => now()->addMonth(), 'status' => 'ACTIVE']);
    }

    private function failsWith(string $code, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected '.$code);
        } catch (HttpResponseException $e) {
            $this->assertSame($code, $e->getResponse()->getData(true)['code']);
        }
    }

    public function test_registration_is_stable_and_cannot_be_rebound_using_a_request_body(): void
    {
        $user = User::factory()->create();
        $session = $this->deviceSession($user);
        $this->api('POST', '/devices/register', ['device_id' => 'spoofed-device'], $session['token'], 'spoofed-header')->assertOk()->assertJsonPath('data.devices.0.is_current', true);
        $this->assertSame('phone', DeviceSession::findOrFail($session['session_id'])->device->device_identifier);
        $this->assertSame(1, TvDevice::where('user_id', $user->id)->count());
        $this->api('GET', '/devices', [], $session['refresh_token'])->assertUnauthorized();
    }

    public function test_free_user_pairing_mints_independent_hashed_tokens_and_is_one_time(): void
    {
        $user = User::factory()->create();
        $phone = $this->deviceSession($user);
        $challenge = $this->challenge();
        $this->assertMatchesRegularExpression('/^[0-9]{8}$/', $challenge['user_code']);
        $this->assertStringNotContainsString($challenge['device_code'], $challenge['qr_payload']);
        $this->assertSame(hash('sha256', $challenge['device_code']), TvDeviceCode::firstOrFail()->device_code_hash);
        $this->api('POST', '/tv/auth/device-code/inspect', ['user_code' => $challenge['user_code']])->assertOk()->assertJsonPath('data.device.name', 'Living Room TV')->assertJsonMissingPath('data.device.device_identifier');
        $this->api('POST', '/tv/auth/device-code/activate', ['user_code' => $challenge['user_code']])->assertUnauthorized();
        $this->api('POST', '/tv/auth/device-code/activate', ['user_code' => $challenge['user_code']], $phone['token'])->assertOk();
        $tv = $this->api('POST', '/tv/auth/device-code/poll', ['device_code' => $challenge['device_code']], null, 'living-room')->assertOk()->json('data');
        $this->assertNotSame($phone['token'], $tv['token']);
        $this->assertNotSame($phone['session_id'], $tv['session_id']);
        $this->assertNotSame($phone['refresh_token'], $tv['refresh_token']);
        $this->assertSame(2, DeviceSession::where('user_id', $user->id)->count());
        $this->api('POST', '/tv/auth/device-code/poll', ['device_code' => $challenge['device_code']])->assertStatus(409)->assertJsonPath('code', 'PAIRING_ALREADY_USED');
        $this->api('POST', '/tv/auth/device-code/activate', ['user_code' => $challenge['user_code']], $phone['token'])->assertStatus(409);
        $this->api('GET', '/devices', [], $phone['token'])->assertOk();
    }

    public function test_invalid_expired_cancelled_and_fast_polled_challenges_do_not_sign_out_the_approver(): void
    {
        $user = User::factory()->create();
        $phone = $this->deviceSession($user);
        $challenge = $this->challenge();
        $this->api('POST', '/tv/auth/device-code/poll', ['device_code' => str_repeat('x', 80)])->assertNotFound();
        $this->api('POST', '/tv/auth/device-code/inspect', ['user_code' => 'bad'])->assertUnprocessable();
        $this->api('POST', '/tv/auth/device-code/poll', ['device_code' => $challenge['device_code']])->assertOk();
        $this->api('POST', '/tv/auth/device-code/poll', ['device_code' => $challenge['device_code']])->assertStatus(429);
        $this->api('POST', '/tv/auth/device-code/cancel', ['device_code' => $challenge['device_code']])->assertOk();
        $this->api('POST', '/tv/auth/device-code/activate', ['user_code' => $challenge['user_code']], $phone['token'])->assertStatus(410)->assertJsonPath('code', 'PAIRING_CANCELLED');
        $expired = $this->challenge('expired-tv');
        TvDeviceCode::where('user_code', $expired['user_code'])->update(['expires_at' => now()->subSecond()]);
        $this->api('POST', '/tv/auth/device-code/activate', ['user_code' => $expired['user_code']], $phone['token'])->assertStatus(410)->assertJsonPath('code', 'PAIRING_CODE_EXPIRED');
        $this->api('GET', '/devices', [], $phone['token'])->assertOk();
    }

    public function test_pairing_cannot_overwrite_an_installation_owned_by_another_account(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $existing = $this->deviceSession($alice, 'shared-hardware');
        $phone = $this->deviceSession($bob);
        $tv = $this->paired($bob, $phone, 'shared-hardware');
        $this->assertSame($alice->id, DeviceSession::findOrFail($existing['session_id'])->user_id);
        $this->assertSame($bob->id, DeviceSession::findOrFail($tv['session_id'])->user_id);
        $this->api('GET', '/devices', [], $existing['token'])->assertOk();
    }

    public function test_refresh_and_logout_leave_other_devices_alive_and_logout_releases_a_slot(): void
    {
        $user = User::factory()->create();
        $phone = $this->deviceSession($user);
        $tv = $this->paired($user, $phone);
        $rotated = $this->api('POST', '/auth/refresh', ['refresh_token' => $tv['refresh_token']], null, 'living-room')->assertOk()->json('data');
        $this->api('GET', '/devices', [], $phone['token'])->assertOk();
        $this->api('POST', '/auth/logout', [], $rotated['token'])->assertOk();
        $this->api('GET', '/devices', [], $phone['token'])->assertOk()->assertJsonCount(1, 'data.devices');
        $this->api('POST', '/auth/refresh', ['refresh_token' => $rotated['refresh_token']])->assertUnauthorized();
    }

    public function test_revocation_is_account_scoped_and_revokes_access_refresh_and_playback(): void
    {
        $user = User::factory()->create();
        $phone = $this->deviceSession($user);
        $tv = $this->paired($user, $phone);
        $foreign = $this->deviceSession(User::factory()->create(), 'foreign');
        $tvId = DeviceSession::findOrFail($tv['session_id'])->tv_device_id;
        $this->api('DELETE', '/devices/'.$tvId, [], $foreign['token'])->assertNotFound();
        $request = $this->requestFor($tv);
        $movie = Movie::factory()->create(['is_free' => true]);
        $lease = app(PlaybackLeaseService::class)->reserve($request, $request->user(), $movie->id, 'MOVIE');
        $this->api('DELETE', '/devices/'.$tvId, [], $phone['token'])->assertOk();
        $this->assertNotNull($lease->fresh()->ended_at);
        $this->api('GET', '/devices', [], $tv['token'])->assertUnauthorized();
        $this->api('POST', '/auth/refresh', ['refresh_token' => $tv['refresh_token']])->assertUnauthorized();
        $this->api('GET', '/devices', [], $phone['token'])->assertOk();
    }

    public function test_sign_out_others_includes_tokens_not_yet_imported(): void
    {
        $user = User::factory()->create();
        $phone = $this->deviceSession($user);
        $tv = $this->paired($user, $phone);
        $legacy = $user->createToken('old-app')->plainTextToken;
        $this->api('POST', '/devices/revoke-others', [], $phone['token'])->assertOk();
        $this->api('GET', '/devices', [], $tv['token'])->assertUnauthorized();
        $this->api('GET', '/devices', [], $legacy)->assertUnauthorized();
        $this->api('GET', '/devices', [], $phone['token'])->assertOk();
    }

    public function test_limits_apply_on_new_devices_but_not_existing_sessions_after_downgrade(): void
    {
        app(DeviceSettings::class)->save(['enforce_device_limits' => true, 'default_free_account_device_limit' => 1]);
        $user = User::factory()->create();
        $phone = $this->deviceSession($user);
        $challenge = $this->challenge();
        $this->api('POST', '/tv/auth/device-code/activate', ['user_code' => $challenge['user_code']], $phone['token'])->assertStatus(409)->assertJsonPath('code', 'DEVICE_LIMIT_REACHED');
        $subscription = $this->subscription($user, ['max_linked_devices' => 2]);
        $this->api('POST', '/tv/auth/device-code/activate', ['user_code' => $challenge['user_code']], $phone['token'])->assertOk();
        $tv = $this->api('POST', '/tv/auth/device-code/poll', ['device_code' => $challenge['device_code']])->assertOk()->json('data');
        $subscription->subscriptionPlan->update(['max_linked_devices' => 1]);
        $this->api('GET', '/devices', [], $tv['token'])->assertOk();
        $this->api('POST', '/auth/refresh', ['refresh_token' => $tv['refresh_token']])->assertOk();
        $third = $this->challenge('third');
        $this->api('POST', '/tv/auth/device-code/activate', ['user_code' => $third['user_code']], $phone['token'])->assertStatus(409);
    }

    public function test_slot_is_rechecked_at_completion_and_legacy_tokens_import_without_limit_logout(): void
    {
        app(DeviceSettings::class)->save(['enforce_device_limits' => true, 'default_free_account_device_limit' => 2]);
        $user = User::factory()->create();
        $phone = $this->deviceSession($user);
        $first = $this->challenge('first');
        $second = $this->challenge('second');
        foreach ([$first, $second] as $challenge) {
            $this->api('POST', '/tv/auth/device-code/activate', ['user_code' => $challenge['user_code']], $phone['token'])->assertOk();
        }
        $this->api('POST', '/tv/auth/device-code/poll', ['device_code' => $first['device_code']])->assertOk();
        $this->api('POST', '/tv/auth/device-code/poll', ['device_code' => $second['device_code']])->assertStatus(409)->assertJsonPath('code', 'DEVICE_LIMIT_REACHED');
        $legacy = $user->createToken('legacy')->plainTextToken;
        $this->api('GET', '/devices', [], $legacy, 'old-installation')->assertOk()->assertJsonCount(3, 'data.devices');
        $this->api('GET', '/devices', [], $legacy, 'old-installation')->assertOk();
        $this->assertSame(3, DeviceSession::where('user_id', $user->id)->count());
    }

    public function test_rentals_purchases_and_subscriptions_are_available_on_both_same_account_devices(): void
    {
        $user = User::factory()->create();
        $phone = $this->deviceSession($user);
        $tv = $this->paired($user, $phone);
        $rented = Movie::factory()->create(['is_free' => false, 'is_premium' => false, 'price_rent' => 1000]);
        $bought = Movie::factory()->create(['is_free' => false, 'is_premium' => false, 'price_buy' => 2000]);
        $premium = Movie::factory()->create(['is_free' => false, 'is_premium' => true]);
        UserRental::create(['user_id' => $user->id, 'rentable_type' => Movie::class, 'rentable_id' => $rented->id, 'rented_at' => now(), 'expires_at' => now()->addDay(), 'is_active' => true]);
        UserPurchase::create(['user_id' => $user->id, 'purchasable_type' => Movie::class, 'purchasable_id' => $bought->id, 'purchased_at' => now()]);
        $this->subscription($user);
        foreach ([$phone, $tv] as $session) {
            foreach ([$rented, $bought, $premium] as $movie) {
                $this->api('POST', '/access/check', ['media_id' => $movie->id, 'media_type' => 'MOVIE'], $session['token'])->assertOk()->assertJsonPath('has_access', true);
            }
        }
    }

    public function test_subscription_sharing_requires_consent_limits_members_and_never_shares_purchases(): void
    {
        app(DeviceSettings::class)->save(['sharing_enabled' => true]);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $third = User::factory()->create();
        $ownerSession = $this->deviceSession($owner);
        $memberSession = $this->deviceSession($member);
        $thirdSession = $this->deviceSession($third);
        $subscription = $this->subscription($owner);
        $premium = Movie::factory()->create(['is_free' => false, 'is_premium' => true]);
        $bought = Movie::factory()->create(['is_free' => false, 'is_premium' => false, 'price_buy' => 2000]);
        UserPurchase::create(['user_id' => $owner->id, 'purchasable_type' => Movie::class, 'purchasable_id' => $bought->id, 'purchased_at' => now()]);
        $this->api('POST', '/subscription-sharing/invitations', ['email' => $member->email], $ownerSession['token'])->assertOk();
        $invitation = SubscriptionGroupMember::firstOrFail();
        $this->assertNull(app(DeviceAccessPolicy::class)->subscription($member));
        $this->api('POST', '/subscription-sharing/invitations', ['email' => $third->email], $ownerSession['token'])->assertStatus(409)->assertJsonPath('code', 'SHARED_MEMBER_LIMIT_REACHED');
        $this->api('POST', '/subscription-sharing/'.$invitation->id.'/accept', [], $thirdSession['token'])->assertNotFound();
        $this->api('POST', '/subscription-sharing/'.$invitation->id.'/accept', [], $memberSession['token'])->assertOk();
        $this->assertTrue(app(MediaAccessService::class)->evaluate($premium, $member)['has_access']);
        $this->assertFalse(app(MediaAccessService::class)->evaluate($bought, $member)['has_access']);
        $this->api('GET', '/auth/me', [], $memberSession['token'])->assertOk()->assertJsonPath('data.plan', 'Test Monthly');
        $this->api('POST', '/subscription-sharing/invitations', ['email' => $third->email], $memberSession['token'])->assertForbidden();
        $subscription->update(['expires_at' => now()->subSecond()]);
        $this->assertFalse(app(MediaAccessService::class)->evaluate($premium, $member)['has_access']);
        $this->api('GET', '/devices', [], $memberSession['token'])->assertOk();
        $subscription->update(['expires_at' => now()->addMonth()]);
        $this->assertTrue(app(MediaAccessService::class)->evaluate($premium, $member)['has_access']);
        $this->api('DELETE', '/subscription-sharing/'.$invitation->id, [], $memberSession['token'])->assertOk();
        $this->assertFalse(app(MediaAccessService::class)->evaluate($premium, $member)['has_access']);
    }

    public function test_sharing_downgrade_suspends_excess_members_without_removing_their_sessions(): void
    {
        app(DeviceSettings::class)->save(['sharing_enabled' => true]);
        $owner = User::factory()->create();
        $subscription = $this->subscription($owner, ['max_shared_members' => 2]);
        $session = $this->deviceSession($owner);
        $members = [];
        foreach (range(1, 2) as $n) {
            $user = User::factory()->create();
            $memberSession = $this->deviceSession($user);
            $this->api('POST', '/subscription-sharing/invitations', ['email' => $user->email], $session['token'])->assertOk();
            $id = SubscriptionGroupMember::where('user_id', $user->id)->value('id');
            $this->api('POST', '/subscription-sharing/'.$id.'/accept', [], $memberSession['token'])->assertOk();
            $members[] = [$user, $memberSession];
        }
        $subscription->subscriptionPlan->update(['max_shared_members' => 1]);
        $this->assertNotNull(app(DeviceAccessPolicy::class)->subscription($members[0][0]));
        $this->assertNull(app(DeviceAccessPolicy::class)->subscription($members[1][0]));
        $this->api('GET', '/devices', [], $members[1][1]['token'])->assertOk();
    }

    public function test_stream_limit_heartbeats_end_and_stale_cleanup_are_device_bound(): void
    {
        app(DeviceSettings::class)->save(['enforce_stream_limits' => true]);
        $user = User::factory()->create();
        $a = $this->deviceSession($user);
        $b = $this->deviceSession($user, 'tv');
        $movie = Movie::factory()->create(['is_free' => true]);
        $service = app(PlaybackLeaseService::class);
        $requestA = $this->requestFor($a);
        $requestB = $this->requestFor($b);
        $lease = $service->reserve($requestA, $requestA->user(), $movie->id, 'MOVIE');
        $this->failsWith('CONCURRENT_STREAM_LIMIT', fn () => $service->reserve($requestB, $requestB->user(), $movie->id, 'MOVIE'));
        $this->api('POST', '/playback/leases/'.$lease->session_uuid, [], $b['token'])->assertNotFound();
        $this->api('POST', '/playback/leases/'.$lease->session_uuid, [], $a['token'])->assertOk();
        $this->assertNull($lease->fresh()->ended_at);
        $this->api('POST', '/playback/leases/'.$lease->session_uuid, ['ended' => true], $a['token'])->assertOk();
        $other = $service->reserve($requestB, $requestB->user(), $movie->id, 'MOVIE');
        $other->update(['lease_expires_at' => now()->subSecond()]);
        $this->artisan('devices:cleanup')->assertSuccessful();
        $this->assertNotNull($other->fresh()->ended_at);
        $service->reserve($requestA, $requestA->user(), $movie->id, 'MOVIE');
        $this->api('POST', '/playback/leases/'.$other->session_uuid, [], $b['token'])->assertStatus(409);
    }

    public function test_an_expired_lease_is_revived_by_its_heartbeat_unless_superseded(): void
    {
        $user = User::factory()->create();
        $session = $this->deviceSession($user);
        $request = $this->requestFor($session);
        $movie = Movie::factory()->create(['is_free' => true]);
        $service = app(PlaybackLeaseService::class);
        $lease = $service->reserve($request, $request->user(), $movie->id, 'MOVIE');

        // Heartbeats arrived late (slow network, paused TV): the lease timed out.
        $lease->update(['lease_expires_at' => now()->subMinutes(5)]);
        $this->api('POST', '/playback/leases/'.$lease->session_uuid, [], $session['token'])->assertOk();
        $this->assertNull($lease->fresh()->ended_at);
        $this->assertTrue($lease->fresh()->lease_expires_at->isFuture());

        // Tidied up by the cleanup job while the viewer was away: still revived.
        $lease->update(['lease_expires_at' => now()->subSecond()]);
        $this->artisan('devices:cleanup')->assertSuccessful();
        $this->assertNotNull($lease->fresh()->ended_at);
        $this->api('POST', '/playback/leases/'.$lease->session_uuid, [], $session['token'])->assertOk();
        $this->assertNull($lease->fresh()->ended_at);

        // A newer playback on the same device supersedes it for good.
        $newer = $service->reserve($request, $request->user(), $movie->id, 'MOVIE');
        $this->api('POST', '/playback/leases/'.$lease->session_uuid, [], $session['token'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'PLAYBACK_SESSION_EXPIRED');
        $this->api('POST', '/playback/leases/'.$newer->session_uuid, [], $session['token'])->assertOk();
    }

    public function test_subscription_expiry_blocks_heartbeat_without_invalidating_authentication(): void
    {
        $user = User::factory()->create();
        $session = $this->deviceSession($user);
        $subscription = $this->subscription($user);
        $movie = Movie::factory()->create(['is_free' => false, 'is_premium' => true]);
        $request = $this->requestFor($session);
        $lease = app(PlaybackLeaseService::class)->reserve($request, $request->user(), $movie->id, 'MOVIE');
        $subscription->update(['expires_at' => now()->subSecond()]);
        $this->api('POST', '/playback/leases/'.$lease->session_uuid, [], $session['token'])->assertForbidden();
        $this->api('GET', '/devices', [], $session['token'])->assertOk();
    }

    public function test_a_new_playback_replaces_only_the_previous_lease_on_that_device(): void
    {
        $user = User::factory()->create();
        $session = $this->deviceSession($user);
        $request = $this->requestFor($session);
        $movie = Movie::factory()->create(['is_free' => true]);
        $service = app(PlaybackLeaseService::class);
        $old = $service->reserve($request, $request->user(), $movie->id, 'MOVIE');
        $new = $service->reserve($request, $request->user(), $movie->id, 'MOVIE');
        $this->assertNotSame($old->session_uuid, $new->session_uuid);
        $this->api('POST', '/playback/leases/'.$old->session_uuid, ['ended' => true], $session['token'])->assertOk();
        $this->api('POST', '/playback/leases/'.$new->session_uuid, [], $session['token'])->assertOk();
        $this->api('POST', '/playback/leases/'.$old->session_uuid, [], $session['token'])->assertStatus(409);
    }

    public function test_shared_members_use_the_owners_stream_pool_and_removal_stops_the_heartbeat(): void
    {
        app(DeviceSettings::class)->save(['sharing_enabled' => true, 'enforce_stream_limits' => true]);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $this->subscription($owner);
        $ownerSession = $this->deviceSession($owner);
        $memberSession = $this->deviceSession($member);
        $this->api('POST', '/subscription-sharing/invitations', ['email' => $member->email], $ownerSession['token'])->assertOk();
        $invitation = SubscriptionGroupMember::firstOrFail();
        $this->api('POST', '/subscription-sharing/'.$invitation->id.'/accept', [], $memberSession['token'])->assertOk();
        $movie = Movie::factory()->create(['is_free' => false, 'is_premium' => true]);
        $service = app(PlaybackLeaseService::class);
        $a = $this->requestFor($ownerSession);
        $b = $this->requestFor($memberSession);
        $lease = $service->reserve($b, $b->user(), $movie->id, 'MOVIE');
        $this->failsWith('CONCURRENT_STREAM_LIMIT', fn () => $service->reserve($a, $a->user(), $movie->id, 'MOVIE'));
        $this->api('DELETE', '/subscription-sharing/'.$invitation->id, [], $ownerSession['token'])->assertOk();
        $this->api('POST', '/playback/leases/'.$lease->session_uuid, [], $memberSession['token'])->assertForbidden();
        $this->api('GET', '/devices', [], $memberSession['token'])->assertOk();
    }

    public function test_browser_handoff_is_single_use_and_binds_a_new_independent_session(): void
    {
        $user = User::factory()->create();
        $phone = $this->deviceSession($user);
        $issued = $this->api('POST', '/auth/web-bridge-token', ['next_path' => '/pair/48291736'], $phone['token'])->assertOk()->json('data');
        $web = $this->api('POST', '/auth/web-bridge/consume', ['bridge_token' => $issued['bridge_token']], null, 'browser')->assertOk()->assertJsonPath('data.next_path', '/pair/48291736')->json('data');
        $this->assertNotSame($phone['token'], $web['token']);
        $this->assertSame('browser', DeviceSession::findOrFail($web['session_id'])->device->device_identifier);
        $this->api('POST', '/auth/web-bridge/consume', ['bridge_token' => $issued['bridge_token']], null, 'browser')->assertUnprocessable();
        $this->api('GET', '/devices', [], $phone['token'])->assertOk();
    }

    public function test_player_manifest_registers_a_lease_and_enforces_limits_before_returning_sources(): void
    {
        app(DeviceSettings::class)->save(['enforce_stream_limits' => true]);
        $user = User::factory()->create();
        $phone = $this->deviceSession($user);
        $tv = $this->deviceSession($user, 'tv');
        $movie = Movie::factory()->create(['is_free' => true, 'is_premium' => false, 'video_url' => 'https://media.example.test/movie.mp4']);
        $response = $this->api('GET', '/player/'.$movie->id, [], $phone['token'])->assertOk()->assertJsonStructure(['playback_session' => ['id', 'heartbeat_seconds', 'ttl_seconds']]);
        $this->api('GET', '/player/'.$movie->id, [], $tv['token'])->assertStatus(409)->assertJsonPath('code', 'CONCURRENT_STREAM_LIMIT')->assertJsonMissingPath('videoUrl');
        $this->api('POST', '/playback/leases/'.$response->json('playback_session.id'), [], $phone['token'])->assertOk();
    }

    public function test_paid_manual_grants_keep_their_existing_device_access_until_assigned_a_plan(): void
    {
        app(DeviceSettings::class)->save(['enforce_device_limits' => true, 'default_free_account_device_limit' => 1]);
        $user = User::factory()->create(['plan' => 'ELITE', 'plan_status' => 'ACTIVE', 'renewal_date' => null]);
        $phone = $this->deviceSession($user);
        $this->paired($user, $phone);
        $this->api('GET', '/devices', [], $phone['token'])->assertOk()->assertJsonPath('data.capabilities.plan_name', 'ELITE')->assertJsonPath('data.capabilities.max_linked_devices', null);
    }

    public function test_device_settings_admin_page_uses_existing_role_permissions(): void
    {
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $adminRole = \App\Models\Role::where('name', 'admin')->firstOrFail();
        $this->actingAs(User::factory()->create(['role_id' => $adminRole->id]));
        $this->assertTrue(\App\Filament\Pages\DevicePairingSettings::canAccess());
        $this->get(\App\Filament\Pages\DevicePairingSettings::getUrl())->assertOk();
        $this->actingAs(User::factory()->create(['role_id' => \App\Models\Role::where('name', 'customer')->value('id')]));
        $this->assertFalse(\App\Filament\Pages\DevicePairingSettings::canAccess());
    }

    public function test_device_rename_is_private_and_survives_a_new_login_on_the_same_installation(): void
    {
        $user = User::factory()->create();
        $session = $this->deviceSession($user);
        $foreign = $this->deviceSession(User::factory()->create());
        $id = DeviceSession::findOrFail($session['session_id'])->tv_device_id;
        $this->api('PATCH', '/devices/'.$id, ['name' => 'Bedroom phone'], $foreign['token'])->assertNotFound();
        $this->api('PATCH', '/devices/'.$id, ['name' => 'Bedroom phone'], $session['token'])->assertOk();
        $this->deviceSession($user);
        $this->api('GET', '/devices', [], $session['token'])->assertOk()->assertJsonPath('data.devices.0.name', 'Bedroom phone');
    }

    public function test_password_revocation_invalidates_unconsumed_pairing_and_browser_approvals(): void
    {
        $user = User::factory()->create();
        $phone = $this->deviceSession($user);
        $challenge = $this->challenge();
        $this->api('POST', '/tv/auth/device-code/activate', ['user_code' => $challenge['user_code']], $phone['token'])->assertOk();
        $bridge = $this->api('POST', '/auth/web-bridge-token', [], $phone['token'])->assertOk()->json('data.bridge_token');
        app(AuthSessionService::class)->revokeAllSessions($user);
        $this->api('POST', '/tv/auth/device-code/poll', ['device_code' => $challenge['device_code']])->assertStatus(410)->assertJsonPath('code', 'PAIRING_CANCELLED');
        $this->api('POST', '/auth/web-bridge/consume', ['bridge_token' => $bridge])->assertUnprocessable();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_defaults_and_reseeding_preserve_admin_values_and_existing_sessions(): void
    {
        $user = User::factory()->create();
        $session = $this->deviceSession($user);
        $this->seed(\Database\Seeders\DeviceSettingsSeeder::class);
        $this->assertFalse(app(DeviceSettings::class)->get('enforce_device_limits'));
        $this->assertFalse(app(DeviceSettings::class)->get('enforce_stream_limits'));
        app(DeviceSettings::class)->save(['pairing_enabled' => false, 'default_free_account_device_limit' => 7]);
        $this->seed(\Database\Seeders\DeviceSettingsSeeder::class);
        $this->assertSame(7, app(DeviceSettings::class)->get('default_free_account_device_limit'));
        $this->api('POST', '/tv/auth/device-code')->assertForbidden()->assertJsonPath('code', 'PAIRING_DISABLED');
        $this->api('GET', '/devices', [], $session['token'])->assertOk();
    }
}
