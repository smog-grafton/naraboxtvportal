<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\IoTeCService;
use App\Services\PaymentLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PaymentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);
    }

    private function gateway(): PaymentGateway
    {
        return PaymentGateway::create([
            'name' => 'ioTec Pay',
            'slug' => 'iotec',
            'code' => 'iotec',
            'type' => 'AUTOMATIC',
            'display_name' => 'ioTec Pay',
            'is_active' => true,
            'config' => [
                'client_id' => 'test-client',
                'client_secret' => 'test-secret',
                'wallet_id' => 'test-wallet',
            ],
        ]);
    }

    private function transaction(User $user, PaymentGateway $gateway, Movie $movie, array $overrides = []): PaymentTransaction
    {
        return PaymentTransaction::create(array_merge([
            'user_id' => $user->id,
            'payment_gateway_id' => $gateway->id,
            'gateway_code' => 'iotec',
            'type' => 'BUY',
            'transactionable_type' => Movie::class,
            'transactionable_id' => $movie->id,
            'transaction_ref' => 'NBX-IOT-TEST-'.uniqid(),
            'amount' => 5000,
            'status' => 'PENDING',
            'local_status' => 'waiting',
            'fulfillment_status' => 'pending',
            'gateway_transaction_id' => 'provider-'.uniqid(),
            'external_reference' => 'NBX-EXT-'.uniqid(),
            'provider_code' => 'IOTEC',
        ], $overrides));
    }

    public function test_pending_and_sent_to_vendor_are_not_failures(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $gateway = $this->gateway();
        $movie = Movie::factory()->create();
        $transaction = $this->transaction($user, $gateway, $movie);
        $lifecycle = app(PaymentLifecycleService::class);

        $lifecycle->recordProviderResponse($transaction, [
            'normalized' => 'pending',
            'status' => 'Pending',
            'raw' => ['id' => $transaction->gateway_transaction_id, 'status' => 'Pending', 'statusCode' => 'pending'],
        ]);
        $this->assertDatabaseHas('payment_transactions', [
            'id' => $transaction->id,
            'status' => 'PENDING',
            'local_status' => 'waiting',
        ]);

        $lifecycle->recordProviderResponse($transaction->fresh(), [
            'normalized' => 'processing',
            'status' => 'SentToVendor',
            'raw' => ['id' => $transaction->gateway_transaction_id, 'status' => 'SentToVendor', 'vendor' => 'Airtel'],
        ]);
        $this->assertDatabaseHas('payment_transactions', [
            'id' => $transaction->id,
            'status' => 'PENDING',
            'local_status' => 'processing',
            'provider_status' => 'SentToVendor',
        ]);
    }

    public function test_successful_provider_response_fulfills_once(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $gateway = $this->gateway();
        $movie = Movie::factory()->create();
        $transaction = $this->transaction($user, $gateway, $movie);
        $result = [
            'normalized' => 'success',
            'status' => 'Success',
            'raw' => [
                'id' => $transaction->gateway_transaction_id,
                'status' => 'Success',
                'amount' => 5000,
                'currency' => 'UGX',
            ],
        ];

        app(PaymentLifecycleService::class)->recordProviderResponse($transaction, $result);
        app(PaymentLifecycleService::class)->recordProviderResponse($transaction->fresh(), $result);

        $this->assertDatabaseHas('payment_transactions', [
            'id' => $transaction->id,
            'status' => 'SUCCESS',
            'fulfillment_status' => 'granted',
        ]);
        $this->assertDatabaseCount('user_purchases', 1);
    }

    public function test_late_failed_callback_cannot_downgrade_confirmed_payment(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $gateway = $this->gateway();
        $movie = Movie::factory()->create();
        $transaction = $this->transaction($user, $gateway, $movie);
        $lifecycle = app(PaymentLifecycleService::class);

        $lifecycle->recordProviderResponse($transaction, [
            'normalized' => 'success',
            'status' => 'Success',
            'raw' => ['id' => $transaction->gateway_transaction_id, 'status' => 'Success'],
        ]);
        $lifecycle->recordProviderResponse($transaction->fresh(), [
            'normalized' => 'failed',
            'status' => 'Failed',
            'error' => 'Late stale callback',
            'raw' => ['id' => $transaction->gateway_transaction_id, 'status' => 'Failed'],
        ]);

        $this->assertDatabaseHas('payment_transactions', [
            'id' => $transaction->id,
            'status' => 'SUCCESS',
            'local_status' => 'successful',
            'failure_reason' => null,
        ]);
        $this->assertDatabaseCount('user_purchases', 1);
    }

    public function test_mismatched_success_response_cannot_fulfill_payment(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $gateway = $this->gateway();
        $movie = Movie::factory()->create();
        $transaction = $this->transaction($user, $gateway, $movie);

        app(PaymentLifecycleService::class)->recordProviderResponse($transaction, [
            'normalized' => 'success',
            'status' => 'Success',
            'raw' => [
                'id' => $transaction->gateway_transaction_id,
                'externalId' => $transaction->external_reference,
                'status' => 'Success',
                'amount' => 4999,
                'currency' => 'UGX',
            ],
        ]);

        $this->assertDatabaseHas('payment_transactions', [
            'id' => $transaction->id,
            'status' => 'PENDING',
            'local_status' => 'unknown',
            'fulfillment_status' => 'pending',
        ]);
        $this->assertDatabaseCount('user_purchases', 0);
    }

    public function test_late_success_of_retry_for_a_permanent_purchase_requires_resolution(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $gateway = $this->gateway();
        $movie = Movie::factory()->create();
        $first = $this->transaction($user, $gateway, $movie, ['local_status' => 'stale']);
        $second = $this->transaction($user, $gateway, $movie, [
            'retry_of_transaction_id' => $first->id,
            'gateway_transaction_id' => 'provider-second',
        ]);

        $success = fn (PaymentTransaction $transaction) => app(PaymentLifecycleService::class)
            ->recordProviderResponse($transaction, [
                'normalized' => 'success',
                'status' => 'Success',
                'raw' => ['id' => $transaction->gateway_transaction_id, 'status' => 'Success', 'amount' => 5000],
            ]);

        $success($second);
        $success($first);

        $this->assertDatabaseCount('user_purchases', 1);
        $this->assertDatabaseHas('payment_transactions', [
            'id' => $first->id,
            'status' => 'SUCCESS',
            'fulfillment_status' => 'requires_review',
        ]);
        $this->assertTrue((bool) data_get($first->fresh()->meta, 'duplicate_charge_review_required'));
    }

    public function test_external_reference_lookup_is_used_for_unknown_attempts(): void
    {
        Http::fake([
            '*/connect/token' => Http::response(['access_token' => 'tok', 'expires_in' => 300]),
            '*/api/collections/external-id/*' => Http::response([
                'id' => 'recovered-provider-id',
                'status' => 'Pending',
                'statusCode' => 'pending',
                'statusMessage' => 'Request is being processed',
            ]),
        ]);

        $service = new IoTeCService($this->gateway());
        $result = $service->getStatusByExternalId('NBX-TIMEOUT-1');

        $this->assertSame('pending', $result['normalized']);
        $this->assertSame('Pending', $result['status']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/api/collections/external-id/NBX-TIMEOUT-1'));
    }

    public function test_status_endpoint_cannot_read_another_users_transaction(): void
    {
        Queue::fake();
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $other = User::factory()->create(['email_verified_at' => now()]);
        $transaction = $this->transaction($owner, $this->gateway(), Movie::factory()->create());

        $this->actingAs($other, 'sanctum')
            ->getJson('/api/v1/payments/'.$transaction->transaction_ref.'/status')
            ->assertNotFound();
    }
}
