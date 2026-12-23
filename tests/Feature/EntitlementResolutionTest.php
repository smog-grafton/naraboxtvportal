<?php

namespace Tests\Feature;

use App\Models\CreatorMonetizationSetting;
use App\Models\Movie;
use App\Models\SubscriptionPlan;
use App\Models\TVShow;
use App\Models\User;
use App\Models\UserPurchase;
use App\Models\UserRental;
use App\Models\UserSubscription;
use App\Services\MediaAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EntitlementResolutionTest extends TestCase
{
    use RefreshDatabase;

    private function plan(string $name = 'Monthly'): SubscriptionPlan
    {
        return SubscriptionPlan::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower((string) Str::uuid()),
            'duration_days' => 30,
            'price' => 8500,
            'is_active' => true,
        ]);
    }

    private function activeSubscription(User $user, ?SubscriptionPlan $plan = null): UserSubscription
    {
        $plan ??= $this->plan();

        return UserSubscription::create([
            'user_id' => $user->id,
            'subscription_plan_id' => $plan->id,
            'started_at' => now()->subMinute(),
            'expires_at' => now()->addMonth(),
            'status' => 'ACTIVE',
        ]);
    }

    public function test_an_active_subscription_resolves_identically_for_legacy_movie_and_tv_show_flags(): void
    {
        $user = User::factory()->create();
        $this->activeSubscription($user);
        $movie = Movie::factory()->create(['is_free' => false, 'is_premium' => true]);
        $show = TVShow::factory()->create(['is_free' => false, 'is_premium' => true]);

        $service = app(MediaAccessService::class);

        foreach ([$movie, $show] as $content) {
            $decision = $service->evaluate($content, $user);
            $this->assertTrue($decision['has_access']);
            $this->assertSame('SUBSCRIPTION', $decision['access_type']);
            $this->assertSame('ACCESS_GRANTED', $decision['code']);
        }
    }

    public function test_profile_access_check_and_playback_share_the_same_active_subscription_source(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan('Weekly');
        $this->activeSubscription($user, $plan);
        $movie = Movie::factory()->create(['is_free' => false, 'is_premium' => true]);

        Sanctum::actingAs($user);
        $this->withHeader('X-API-KEY', (string) config('api.key'))
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.planStatus', 'ACTIVE')
            ->assertJsonPath('data.plan', 'Weekly');

        $this->withHeader('X-API-KEY', (string) config('api.key'))
            ->postJson('/api/v1/access/check', ['media_id' => $movie->id, 'media_type' => 'MOVIE'])
            ->assertOk()
            ->assertJsonPath('has_access', true)
            ->assertJsonPath('access_type', 'SUBSCRIPTION')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_approved_content_plan_mapping_uses_plan_ids_not_plan_names(): void
    {
        $user = User::factory()->create();
        $weekly = $this->plan('Weekly');
        $monthly = $this->plan('Monthly');
        $this->activeSubscription($user, $monthly);
        $movie = Movie::factory()->create(['is_free' => false, 'is_premium' => true]);

        CreatorMonetizationSetting::create([
            'content_type' => Movie::class,
            'content_id' => $movie->id,
            'subscription_enabled' => true,
            'subscription_plan_ids' => [$weekly->id],
            'status' => 'approved',
        ]);

        $decision = app(MediaAccessService::class)->evaluate($movie, $user);

        $this->assertFalse($decision['has_access']);
        $this->assertSame('PLAN_NOT_ELIGIBLE', $decision['code']);
        $this->assertSame('Your active subscription does not include this title.', $decision['reason']);
    }

    public function test_purchase_precedes_a_non_matching_subscription_plan_mapping(): void
    {
        $user = User::factory()->create();
        $weekly = $this->plan('Weekly');
        $this->activeSubscription($user, $this->plan('Monthly'));
        $movie = Movie::factory()->create(['is_free' => false, 'is_premium' => true]);
        CreatorMonetizationSetting::create([
            'content_type' => Movie::class,
            'content_id' => $movie->id,
            'subscription_enabled' => true,
            'subscription_plan_ids' => [$weekly->id],
            'status' => 'approved',
        ]);
        UserPurchase::create([
            'user_id' => $user->id,
            'purchasable_type' => Movie::class,
            'purchasable_id' => $movie->id,
            'purchased_at' => now(),
        ]);

        $decision = app(MediaAccessService::class)->evaluate($movie, $user);

        $this->assertTrue($decision['has_access']);
        $this->assertSame('PURCHASED', $decision['access_type']);
    }

    public function test_missing_content_entitlement_is_explicit_instead_of_a_generic_paywall(): void
    {
        $movie = Movie::factory()->create([
            'is_free' => false,
            'is_premium' => false,
            'price_rent' => null,
            'price_buy' => null,
        ]);

        $this->withHeader('X-API-KEY', (string) config('api.key'))
            ->postJson('/api/v1/access/check', ['media_id' => $movie->id, 'media_type' => 'MOVIE'])
            ->assertOk()
            ->assertJsonPath('has_access', false)
            ->assertJsonPath('code', 'ENTITLEMENT_CONFIGURATION_ERROR')
            ->assertJsonPath('access_type', 'CONFIGURATION_ERROR')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->withHeader('X-API-KEY', (string) config('api.key'))
            ->getJson('/api/v1/player/'.$movie->id)
            ->assertStatus(409)
            ->assertJsonPath('code', 'ENTITLEMENT_CONFIGURATION_ERROR');
    }

    public function test_entitlement_snapshot_batches_purchase_rental_and_subscription_state(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan();
        $this->activeSubscription($user, $plan);
        $movie = Movie::factory()->create(['is_free' => false, 'is_premium' => true]);
        $show = TVShow::factory()->create(['is_free' => false, 'is_premium' => true]);

        UserPurchase::create([
            'user_id' => $user->id,
            'purchasable_type' => Movie::class,
            'purchasable_id' => $movie->id,
            'purchased_at' => now()->subDay(),
        ]);
        UserRental::create([
            'user_id' => $user->id,
            'rentable_type' => TVShow::class,
            'rentable_id' => $show->id,
            'rented_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
            'is_active' => true,
        ]);

        Sanctum::actingAs($user);

        $this->withHeader('X-API-KEY', (string) config('api.key'))
            ->getJson('/api/v1/me/entitlements')
            ->assertOk()
            ->assertJsonPath('subscription.active', true)
            ->assertJsonPath('subscription.plan_id', $plan->id)
            ->assertJsonPath('purchases.0.media_type', 'MOVIE')
            ->assertJsonPath('purchases.0.media_id', $movie->id)
            ->assertJsonPath('rentals.0.media_type', 'TV_SHOW')
            ->assertJsonPath('rentals.0.media_id', $show->id)
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_entitlement_snapshot_excludes_expired_rentals_and_keeps_overlapping_ids_distinct(): void
    {
        $user = User::factory()->create();
        $movie = Movie::factory()->create(['id' => 91]);
        $show = TVShow::factory()->create(['id' => 91]);

        UserPurchase::create([
            'user_id' => $user->id,
            'purchasable_type' => Movie::class,
            'purchasable_id' => $movie->id,
            'purchased_at' => now(),
        ]);
        UserRental::create([
            'user_id' => $user->id,
            'rentable_type' => TVShow::class,
            'rentable_id' => $show->id,
            'rented_at' => now()->subDays(2),
            'expires_at' => now()->subMinute(),
            'is_active' => true,
        ]);

        Sanctum::actingAs($user);

        $this->withHeader('X-API-KEY', (string) config('api.key'))
            ->getJson('/api/v1/me/entitlements')
            ->assertOk()
            ->assertJsonPath('purchases.0.media_type', 'MOVIE')
            ->assertJsonPath('purchases.0.media_id', 91)
            ->assertJsonCount(0, 'rentals');
    }
}
