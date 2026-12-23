<?php

namespace Tests\Feature;

use App\Models\DownloadSource;
use App\Models\Movie;
use App\Models\SubscriptionPlan;
use App\Models\TVShow;
use App\Models\User;
use App\Models\UserPurchase;
use App\Models\UserRental;
use App\Models\UserSubscription;
use App\Services\ContaboObjectStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Mockery;
use Tests\TestCase;

class DownloadAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'storage_targets.targets.contabo_nbx.disk' => 'contabo',
            'storage_targets.targets.contabo_nbx.endpoint' => 'https://storage.example.test',
            'storage_targets.targets.contabo_nbx.bucket' => 'nbx',
            'storage_targets.targets.contabo_nbx.public_url' => 'https://storage.example.test/tenant:nbx',
            'storage_targets.targets.contabo_nbx.enabled' => true,
            'services.contabo_object_storage.disk' => 'contabo',
            'services.contabo_object_storage.endpoint' => 'https://storage.example.test',
            'services.contabo_object_storage.bucket' => 'nbx',
            'services.contabo_object_storage.public_url' => 'https://storage.example.test/tenant:nbx',
            'filesystems.disks.contabo.key' => 'test-access-key',
            'filesystems.disks.contabo.secret' => 'test-secret-key',
            'filesystems.disks.contabo.bucket' => 'nbx',
            'filesystems.disks.contabo.endpoint' => 'https://storage.example.test',
            'filesystems.disks.contabo.region' => 'US-central',
            'filesystems.disks.contabo.use_path_style_endpoint' => true,
        ]);
        Storage::forgetDisk('contabo');
    }

    public function test_guest_receives_structured_sign_in_requirement_for_paid_download(): void
    {
        $source = $this->downloadSource([
            'is_free' => false,
            'is_premium' => false,
            'price_buy' => 12000,
        ]);

        $this->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertUnauthorized()
            ->assertJsonPath('code', 'AUTHENTICATION_REQUIRED')
            ->assertJsonPath('requires_auth', true)
            ->assertJsonPath('message', 'Sign in again, then request the download from the title page.');
    }

    public function test_entitled_user_receives_direct_short_lived_url_without_access_token(): void
    {
        $source = $this->downloadSource([
            'is_free' => false,
            'is_premium' => false,
            'price_buy' => 12000,
        ]);
        $user = User::factory()->create();
        UserPurchase::query()->create([
            'user_id' => $user->id,
            'purchasable_type' => Movie::class,
            'purchasable_id' => $source->downloadable_id,
            'purchased_at' => now(),
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertOk()
            ->assertJsonStructure(['download_url', 'expires_at']);

        $downloadUrl = (string) $response->json('download_url');
        $this->assertStringContainsString('X-Amz-', $downloadUrl);
        $this->assertStringNotContainsString('access_token=', $downloadUrl);
        $this->assertStringNotContainsString('/api/v1/downloads/', $downloadUrl);
    }

    public function test_free_download_authorization_remains_backward_compatible_for_guests(): void
    {
        $source = $this->downloadSource([
            'is_free' => true,
            'is_premium' => false,
        ]);

        $this->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertOk()
            ->assertJsonStructure(['download_url', 'expires_at']);
    }

    public function test_contabo_download_uses_short_lived_direct_object_delivery(): void
    {
        $source = $this->downloadSource([
            'is_free' => true,
            'is_premium' => false,
        ]);
        $source->update([
            'url' => 'https://usc1.contabostorage.com/tenant:nbx/videos/movie.mp4',
        ]);

        $contabo = Mockery::mock(ContaboObjectStorageService::class);
        $contabo->shouldReceive('isContaboPublicUrl')->once()->andReturnTrue();
        $contabo->shouldReceive('objectKeyFromPublicUrl')->once()->andReturn('videos/movie.mp4');
        $contabo->shouldReceive('isConfigured')->once()->andReturnTrue();
        $contabo->shouldReceive('diskName')->once()->andReturn('contabo');
        $this->app->instance(ContaboObjectStorageService::class, $contabo);

        $disk = Mockery::mock();
        $disk->shouldReceive('temporaryUrl')
            ->once()
            ->with(
                'videos/movie.mp4',
                Mockery::type(\DateTimeInterface::class),
                Mockery::on(fn (array $options): bool => str_contains(
                    (string) ($options['ResponseContentDisposition'] ?? ''),
                    'attachment;'
                ))
            )
            ->andReturn('https://usc1.contabostorage.com/tenant:nbx/videos/movie.mp4?X-Amz-Signature=test');
        Storage::shouldReceive('disk')->once()->with('contabo')->andReturn($disk);

        $this->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertOk()
            ->assertJsonPath(
                'download_url',
                'https://usc1.contabostorage.com/tenant:nbx/videos/movie.mp4?X-Amz-Signature=test'
            );
    }

    public function test_r2_download_uses_its_recorded_storage_target_for_direct_delivery(): void
    {
        $source = $this->downloadSource([
            'is_free' => true,
            'is_premium' => false,
        ]);
        $source->update([
            'url' => 'https://nbxgen.naraboxtv.com/videos/movie.mp4',
            'storage_target_key' => 'r2_nbx',
        ]);

        $r2 = Mockery::mock(ContaboObjectStorageService::class);
        $r2->shouldReceive('isContaboPublicUrl')->once()->andReturnTrue();
        $r2->shouldReceive('objectKeyFromPublicUrl')->once()->andReturn('videos/movie.mp4');
        $r2->shouldReceive('isConfigured')->once()->andReturnTrue();
        $r2->shouldReceive('diskName')->once()->andReturn('r2');

        $storage = Mockery::mock(ContaboObjectStorageService::class);
        $storage->shouldReceive('forTarget')->once()->with('r2_nbx')->andReturn($r2);
        $this->app->instance(ContaboObjectStorageService::class, $storage);

        $disk = Mockery::mock();
        $disk->shouldReceive('temporaryUrl')
            ->once()
            ->with('videos/movie.mp4', Mockery::type(\DateTimeInterface::class), Mockery::type('array'))
            ->andReturn('https://signed-r2.example/videos/movie.mp4?X-Amz-Signature=test');
        Storage::shouldReceive('disk')->once()->with('r2')->andReturn($disk);

        $this->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertOk()
            ->assertJsonPath(
                'download_url',
                'https://signed-r2.example/videos/movie.mp4?X-Amz-Signature=test'
            );
    }

    public function test_secondary_contabo_download_uses_its_own_recorded_target(): void
    {
        $source = $this->downloadSource([
            'is_free' => true,
            'is_premium' => false,
        ]);
        $source->update([
            'url' => 'https://usc1.contabostorage.com/tenant:nb-nbx/videos/movie.mp4',
            'storage_target_key' => 'contabo_nb_nbx',
        ]);

        $secondary = Mockery::mock(ContaboObjectStorageService::class);
        $secondary->shouldReceive('isContaboPublicUrl')->once()->andReturnTrue();
        $secondary->shouldReceive('objectKeyFromPublicUrl')->once()->andReturn('videos/movie.mp4');
        $secondary->shouldReceive('isConfigured')->once()->andReturnTrue();
        $secondary->shouldReceive('diskName')->once()->andReturn('contabo_nb_nbx');

        $storage = Mockery::mock(ContaboObjectStorageService::class);
        $storage->shouldReceive('forTarget')->once()->with('contabo_nb_nbx')->andReturn($secondary);
        $this->app->instance(ContaboObjectStorageService::class, $storage);

        $disk = Mockery::mock();
        $disk->shouldReceive('temporaryUrl')->once()->andReturn('https://signed-secondary.example/movie.mp4?X-Amz-Signature=test');
        Storage::shouldReceive('disk')->once()->with('contabo_nb_nbx')->andReturn($disk);

        $this->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertOk()
            ->assertJsonPath('download_url', 'https://signed-secondary.example/movie.mp4?X-Amz-Signature=test');
    }

    public function test_recorded_target_mismatch_is_not_signed_against_that_bucket(): void
    {
        $source = $this->downloadSource([
            'is_free' => true,
            'is_premium' => false,
        ]);
        $source->update([
            'url' => 'https://usc1.contabostorage.com/tenant:other-bucket/videos/movie.mp4',
            'storage_target_key' => 'contabo_nbx',
        ]);

        $this->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertStatus(503)
            ->assertJsonPath('code', 'DOWNLOAD_DELIVERY_UNAVAILABLE');
    }

    public function test_unrecognized_remote_source_fails_without_proxying_through_php(): void
    {
        $source = $this->downloadSource([
            'is_free' => true,
            'is_premium' => false,
        ]);
        $source->update(['url' => 'https://objects.example/videos/ranged.mp4']);

        $source->update(['storage_target_key' => null]);

        $this->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertStatus(503)
            ->assertJsonPath('code', 'DOWNLOAD_DELIVERY_UNAVAILABLE')
            ->assertJsonPath('retryable', true)
            ->assertJsonMissingPath('source_url');
    }

    public function test_active_rental_unlocks_a_paid_download(): void
    {
        $source = $this->downloadSource([
            'is_free' => false,
            'price_rent' => 5000,
        ]);
        $user = User::factory()->create();
        UserRental::query()->create([
            'user_id' => $user->id,
            'rentable_type' => Movie::class,
            'rentable_id' => $source->downloadable_id,
            'rented_at' => now()->subDay(),
            'expires_at' => now()->addDays(29),
            'is_active' => true,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertOk()
            ->assertJsonStructure(['download_url', 'expires_at']);
    }

    public function test_active_subscription_unlocks_a_premium_download(): void
    {
        $source = $this->downloadSource([
            'is_free' => false,
            'is_premium' => true,
        ]);
        $user = User::factory()->create();
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Monthly',
            'slug' => 'monthly-test',
            'duration_days' => 30,
            'price' => 10000,
            'is_active' => true,
        ]);
        UserSubscription::query()->create([
            'user_id' => $user->id,
            'subscription_plan_id' => $plan->id,
            'started_at' => now()->subDay(),
            'expires_at' => now()->addDays(29),
            'status' => 'ACTIVE',
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertOk()
            ->assertJsonStructure(['download_url', 'expires_at']);
    }

    public function test_episode_download_uses_the_parent_tv_show_entitlement(): void
    {
        $show = TVShow::factory()->create([
            'is_free' => false,
            'is_premium' => false,
            'price_buy' => 18000,
            'download_enabled' => true,
        ]);
        $season = $show->seasons()->create([
            // Retained by the transitional schema while seasons also belong
            // to TV shows; production rows already carry this legacy key.
            'media_id' => Movie::factory()->create()->id,
            'number' => 1,
            'title' => 'Season 1',
        ]);
        $episode = $season->episodes()->create([
            'number' => 1,
            'title' => 'Pilot',
            'download_enabled' => true,
        ]);
        $source = $episode->downloadSources()->create([
            'type' => 'url',
            'url' => $this->defaultObjectUrl('videos/episode.mp4'),
            'storage_target_key' => 'contabo_nbx',
            'quality' => '480p',
            'format' => 'mp4',
            'label' => '480p MP4',
            'is_active' => true,
        ]);
        $user = User::factory()->create();
        UserPurchase::query()->create([
            'user_id' => $user->id,
            'purchasable_type' => TVShow::class,
            'purchasable_id' => $show->id,
            'purchased_at' => now(),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertOk()
            ->assertJsonStructure(['download_url', 'expires_at']);
    }

    public function test_expired_rental_returns_a_stable_entitlement_code(): void
    {
        $source = $this->downloadSource([
            'is_free' => false,
            'price_rent' => 5000,
        ]);
        $user = User::factory()->create();
        UserRental::query()->create([
            'user_id' => $user->id,
            'rentable_type' => Movie::class,
            'rentable_id' => $source->downloadable_id,
            'rented_at' => now()->subDays(31),
            'expires_at' => now()->subDay(),
            'is_active' => false,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertForbidden()
            ->assertJsonPath('code', 'ENTITLEMENT_EXPIRED')
            ->assertJsonPath('requires_payment', true);
    }

    public function test_user_without_entitlement_receives_a_stable_purchase_code(): void
    {
        $source = $this->downloadSource([
            'is_free' => false,
            'price_buy' => 12000,
        ]);
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertForbidden()
            ->assertJsonPath('code', 'PURCHASE_REQUIRED')
            ->assertJsonPath('requires_payment', true);
    }

    public function test_storage_configuration_failure_returns_a_safe_retryable_error_without_a_laravel_proxy_url(): void
    {
        $source = $this->downloadSource([
            'is_free' => true,
            'is_premium' => false,
        ]);
        $source->update(['storage_target_key' => 'not-a-target']);

        $this->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertStatus(503)
            ->assertJsonPath('code', 'DOWNLOAD_DELIVERY_UNAVAILABLE')
            ->assertJsonPath('retryable', true)
            ->assertJsonMissingPath('source_url');
    }

    public function test_existing_laravel_signed_download_route_redirects_to_object_storage(): void
    {
        $source = $this->downloadSource([
            'is_free' => true,
            'is_premium' => false,
        ]);
        $legacyUrl = URL::temporarySignedRoute('downloads.file', now()->addMinutes(5), ['id' => $source->id]);

        $this->get($legacyUrl)
            ->assertRedirect()
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_expired_laravel_signed_download_route_returns_a_stable_error(): void
    {
        $source = $this->downloadSource([
            'is_free' => true,
            'is_premium' => false,
        ]);
        $expiredUrl = URL::temporarySignedRoute('downloads.file', now()->subMinute(), ['id' => $source->id]);

        $this->getJson($expiredUrl)
            ->assertForbidden()
            ->assertJsonPath('code', 'DOWNLOAD_LINK_EXPIRED')
            ->assertJsonPath('link_expired', true);
    }

    public function test_inactive_disabled_and_restricted_sources_are_rejected_before_delivery(): void
    {
        $inactive = $this->downloadSource(['is_free' => true, 'is_premium' => false]);
        $inactive->update(['is_active' => false]);
        $this->postJson("/api/v1/downloads/{$inactive->id}/authorize")
            ->assertNotFound()
            ->assertJsonPath('code', 'DOWNLOAD_SOURCE_UNAVAILABLE');

        $disabled = $this->downloadSource(['is_free' => true, 'is_premium' => false, 'download_enabled' => false]);
        $this->postJson("/api/v1/downloads/{$disabled->id}/authorize")
            ->assertForbidden()
            ->assertJsonPath('code', 'DOWNLOADS_DISABLED');

        $restricted = $this->downloadSource(['is_free' => true, 'is_premium' => false, 'content_status' => 'dmca_removed']);
        $this->postJson("/api/v1/downloads/{$restricted->id}/authorize")
            ->assertForbidden()
            ->assertJsonPath('code', 'CONTENT_RESTRICTED');
    }

    public function test_configured_legacy_local_file_is_handed_to_nginx_not_php(): void
    {
        config(['services.downloads.local_accel_internal_prefix' => '/_narabox-protected-downloads']);
        $movie = Movie::factory()->create([
            'is_free' => true,
            'is_premium' => false,
            'download_enabled' => true,
        ]);
        $source = $movie->downloadSources()->create([
            'type' => 'local',
            'file_path' => 'downloads/legacy movie.mp4',
            'quality' => '480p',
            'format' => 'mp4',
            'is_active' => true,
        ]);

        $authorization = $this->postJson("/api/v1/downloads/{$source->id}/authorize")
            ->assertOk();

        $this->get((string) $authorization->json('download_url'))
            ->assertOk()
            ->assertHeader('X-Accel-Redirect', '/_narabox-protected-downloads/downloads/legacy%20movie.mp4')
            ->assertHeader('Content-Disposition');
    }

    public function test_long_lived_access_tokens_are_not_accepted_in_download_urls(): void
    {
        $source = $this->downloadSource([
            'is_free' => false,
            'is_premium' => false,
            'price_buy' => 12000,
        ]);
        $user = User::factory()->create();
        UserPurchase::query()->create([
            'user_id' => $user->id,
            'purchasable_type' => Movie::class,
            'purchasable_id' => $source->downloadable_id,
            'purchased_at' => now(),
        ]);

        $token = $user->createToken('legacy-download-link')->plainTextToken;

        $this->getJson("/api/v1/downloads/{$source->id}?access_token=".urlencode($token))
            ->assertUnauthorized()
            ->assertJsonPath('requires_auth', true);
    }

    private function downloadSource(array $movieAttributes): DownloadSource
    {
        $movie = Movie::factory()->create(array_merge([
            'download_enabled' => true,
        ], $movieAttributes));

        return $movie->downloadSources()->create([
            'type' => 'url',
            'url' => $this->defaultObjectUrl('videos/movie.mp4'),
            'storage_target_key' => 'contabo_nbx',
            'quality' => '480p',
            'format' => 'mp4',
            'label' => '480p MP4',
            'is_active' => true,
        ]);
    }

    private function defaultObjectUrl(string $key): string
    {
        return rtrim((string) config('storage_targets.targets.contabo_nbx.public_url'), '/').'/'.$key;
    }
}
