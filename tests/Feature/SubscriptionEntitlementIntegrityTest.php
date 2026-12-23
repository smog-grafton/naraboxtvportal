<?php

namespace Tests\Feature;

use App\Events\PaymentSucceeded;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\SubscriptionEntitlementOperation;
use App\Models\SubscriptionGrant;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserSubscription;
use App\Services\PaymentApprovalService;
use App\Services\SubscriptionEntitlementService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class SubscriptionEntitlementIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 12:00:00 UTC');
        Event::fake([PaymentSucceeded::class]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_two_independent_daily_payments_preserve_start_and_grant_48_hours(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan('Daily Access', 1);

        $first = $this->subscriptionPayment($user, $plan);
        PaymentApprovalService::grantAccess($first);
        $subscription = UserSubscription::sole();
        $firstStart = $subscription->started_at->copy();
        $firstExpiry = $subscription->expires_at->copy();

        Carbon::setTestNow('2026-12-09 16:00:00 UTC');
        $second = $this->subscriptionPayment($user, $plan);
        PaymentApprovalService::grantAccess($second);

        $subscription->refresh();
        $this->assertSame($firstStart->toIso8601String(), $subscription->started_at->toIso8601String());
        $this->assertSame($firstExpiry->addDay()->toIso8601String(), $subscription->expires_at->toIso8601String());
        $this->assertDatabaseCount('user_subscriptions', 1);
        $this->assertDatabaseCount('subscription_entitlement_operations', 2);
        $this->assertDatabaseHas('payment_transactions', ['id' => $first->id, 'fulfillment_status' => 'granted']);
        $this->assertDatabaseHas('payment_transactions', ['id' => $second->id, 'fulfillment_status' => 'granted']);
    }

    public function test_same_payment_callback_is_fulfilled_only_once(): void
    {
        $user = User::factory()->create();
        $payment = $this->subscriptionPayment($user, $this->plan('One Day', 1));

        PaymentApprovalService::grantAccess($payment);
        PaymentApprovalService::grantAccess($payment->fresh());

        $this->assertDatabaseCount('subscription_entitlement_operations', 1);
        $this->assertDatabaseCount('user_subscriptions', 1);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    }

    public function test_a_different_plan_is_scheduled_without_replacing_paid_access(): void
    {
        $user = User::factory()->create();
        $daily = $this->plan('Daily', 1);
        $weekly = $this->plan('Weekly', 7);
        $first = $this->subscriptionPayment($user, $daily);
        PaymentApprovalService::grantAccess($first);
        $current = UserSubscription::sole();

        $second = $this->subscriptionPayment($user, $weekly);
        PaymentApprovalService::grantAccess($second);

        $scheduled = UserSubscription::query()->where('subscription_plan_id', $weekly->id)->sole();
        $this->assertSame('SCHEDULED', $scheduled->status);
        $this->assertSame($current->expires_at->toIso8601String(), $scheduled->started_at->toIso8601String());
        $state = app(SubscriptionEntitlementService::class)->resolve($user);
        $this->assertSame('ACTIVE', $state['effective_status']);
        $this->assertSame($daily->id, $state['plan_id']);
    }

    public function test_scheduled_entitlement_is_not_active_before_its_start(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan('Future', 7);
        $subscription = UserSubscription::create([
            'user_id' => $user->id,
            'subscription_plan_id' => $plan->id,
            'started_at' => now()->addDay(),
            'expires_at' => now()->addDays(8),
            'status' => 'SCHEDULED',
        ]);

        $this->assertFalse($subscription->isActive());
        $state = app(SubscriptionEntitlementService::class)->resolve($user);
        $this->assertFalse($state['has_active_subscription']);
        $this->assertSame('SCHEDULED', $state['effective_status']);
        $this->assertSame('ENTITLEMENT_SCHEDULED', $state['access_reason_code']);
    }

    public function test_complimentary_grant_is_durable_and_does_not_create_financial_transaction(): void
    {
        $user = User::factory()->create();
        $actor = User::factory()->create();
        $plan = $this->plan('Comp Day', 1);

        $grant = app(SubscriptionEntitlementService::class)->grant($user, $plan, [
            'grant_type' => 'COMPENSATION',
            'reason' => 'Synthetic support incident',
            'idempotency_key' => 'test-grant-'.Str::uuid(),
            'periods' => 2,
            'extend_existing' => true,
        ], $actor);

        $this->assertInstanceOf(SubscriptionGrant::class, $grant);
        $this->assertDatabaseCount('payment_transactions', 0);
        $this->assertDatabaseHas('subscription_grants', ['id' => $grant->id, 'grant_type' => 'COMPENSATION']);
        $this->assertDatabaseHas('subscription_entitlement_operations', ['subscription_grant_id' => $grant->id]);
        $this->assertTrue(app(SubscriptionEntitlementService::class)->resolve($user)['has_active_subscription']);
    }

    private function plan(string $name, int $duration): SubscriptionPlan
    {
        return SubscriptionPlan::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower((string) Str::uuid()),
            'duration_days' => $duration,
            'price' => 1000,
            'is_active' => true,
        ]);
    }

    private function subscriptionPayment(User $user, SubscriptionPlan $plan): PaymentTransaction
    {
        $gateway = PaymentGateway::firstOrCreate(['slug' => 'test-gateway'], [
            'name' => 'Test gateway', 'code' => 'TEST', 'display_name' => 'Test gateway', 'type' => 'AUTOMATIC', 'is_active' => true,
        ]);

        return PaymentTransaction::create([
            'user_id' => $user->id,
            'payment_gateway_id' => $gateway->id,
            'gateway_code' => $gateway->code,
            'type' => 'SUBSCRIPTION',
            'subscription_plan_id' => $plan->id,
            'transaction_ref' => 'sub-test-'.Str::uuid(),
            'amount' => $plan->price,
            'status' => 'SUCCESS',
            'local_status' => 'successful',
            'fulfillment_status' => 'pending',
            'raw_request' => ['currency' => 'UGX'],
        ]);
    }
}
