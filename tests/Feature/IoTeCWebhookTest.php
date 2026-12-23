<?php

namespace Tests\Feature;

use App\Jobs\ReconcilePaymentTransaction;
use App\Models\CreatorWithdrawalRequest;
use App\Models\Movie;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\PaymentLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class IoTeCWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-only-iotec-callback-token';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'api.enabled' => false,
            'services.iotec.webhook_token' => self::TOKEN,
        ]);
        Queue::fake();
    }

    private function headers(?string $token = self::TOKEN): array
    {
        return $token === null ? [] : ['X-NaraBox-IOTec-Token' => $token];
    }

    private function gateway(): PaymentGateway
    {
        return PaymentGateway::firstOrCreate(['slug' => 'iotec'], [
            'name' => 'ioTec Pay',
            'code' => 'iotec',
            'type' => 'AUTOMATIC',
            'display_name' => 'ioTec Pay',
            'is_active' => true,
            'config' => [],
        ]);
    }

    private function transaction(array $overrides = []): PaymentTransaction
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $movie = Movie::factory()->create();
        $reference = 'NBX-IOT-WEBHOOK-'.uniqid();

        return PaymentTransaction::create(array_merge([
            'user_id' => $user->id,
            'payment_gateway_id' => $this->gateway()->id,
            'gateway_code' => 'iotec',
            'type' => 'BUY',
            'transactionable_type' => Movie::class,
            'transactionable_id' => $movie->id,
            'transaction_ref' => $reference,
            'external_reference' => $reference,
            'gateway_transaction_id' => 'provider-'.uniqid(),
            'provider_code' => 'IOTEC',
            'amount' => 1000,
            'status' => 'PENDING',
            'local_status' => 'waiting',
            'fulfillment_status' => 'pending',
        ], $overrides));
    }

    public function test_collection_callback_requires_the_dedicated_header(): void
    {
        $payload = ['id' => 'unknown', 'externalId' => 'NBX-UNKNOWN', 'status' => 'SentToVendor'];

        $this->postJson('/api/v1/iotec/webhook', $payload)->assertUnauthorized();
        $this->postJson('/api/v1/iotec/webhook', $payload, $this->headers('wrong'))->assertUnauthorized();
        $this->postJson('/api/v1/iotec/webhook', $payload, ['X-Webhook-Token' => self::TOKEN])->assertUnauthorized();
        $this->postJson('/api/v1/iotec/webhook', $payload, $this->headers())
            ->assertStatus(202)
            ->assertJsonPath('matched', false);
    }

    public function test_sent_to_vendor_updates_collection_without_fulfilling(): void
    {
        $transaction = $this->transaction();

        $this->postJson('/api/v1/iotec/webhook', [
            'id' => $transaction->gateway_transaction_id,
            'externalId' => $transaction->transaction_ref,
            'status' => 'SentToVendor',
            'statusCode' => 'sent_to_vendor',
            'statusMessage' => 'Sent to Airtel',
        ], $this->headers())->assertOk()->assertJsonPath('matched', true);

        $this->assertDatabaseHas('payment_transactions', [
            'id' => $transaction->id,
            'status' => 'PENDING',
            'local_status' => 'processing',
            'provider_status' => 'SentToVendor',
            'access_granted_at' => null,
        ]);
        $this->assertNotNull($transaction->fresh()->raw_callback);
        Queue::assertPushed(ReconcilePaymentTransaction::class, function (ReconcilePaymentTransaction $job): bool {
            return $job->queue === config('queue.priorities.payments')
                && $job->connection === config('queue.priorities.connections.payments');
        });
    }

    public function test_authenticated_success_callback_fulfills_immediately_and_duplicate_delivery_is_safe(): void
    {
        $transaction = $this->transaction();
        $payload = [
            'id' => $transaction->gateway_transaction_id,
            'externalId' => $transaction->transaction_ref,
            'status' => 'Success',
            'amount' => 1000,
            'currency' => 'UGX',
        ];

        $this->postJson('/api/v1/iotec/webhook', $payload, $this->headers())->assertOk();
        $this->postJson('/api/v1/iotec/webhook', $payload, $this->headers())->assertOk();

        // Authenticated, matched callbacks grant access without queue processing.
        $this->assertDatabaseHas('payment_transactions', [
            'id' => $transaction->id,
            'status' => 'SUCCESS',
            'provider_status' => 'Success',
            'fulfillment_status' => 'granted',
        ]);
        $this->assertDatabaseCount('user_purchases', 1);
        Queue::assertNotPushed(ReconcilePaymentTransaction::class);

        // Simulate the queued authoritative status lookup completing successfully twice.
        $verified = ['normalized' => 'success', 'status' => 'Success', 'raw' => $payload];
        app(PaymentLifecycleService::class)->recordProviderResponse($transaction->fresh(), $verified);
        app(PaymentLifecycleService::class)->recordProviderResponse($transaction->fresh(), $verified);
        $this->assertDatabaseCount('user_purchases', 1);
    }

    public function test_failed_and_unknown_collection_statuses_remain_truthful(): void
    {
        $failed = $this->transaction();
        $this->postJson('/api/v1/iotec/webhook', [
            'id' => $failed->gateway_transaction_id,
            'externalId' => $failed->transaction_ref,
            'status' => 'Failed',
            'statusMessage' => 'Insufficient funds',
        ], $this->headers())->assertOk();
        $this->assertDatabaseHas('payment_transactions', [
            'id' => $failed->id,
            'status' => 'FAILED',
            'failure_reason' => 'Insufficient funds',
        ]);

        $unknown = $this->transaction();
        $this->postJson('/api/v1/iotec/webhook', [
            'id' => $unknown->gateway_transaction_id,
            'externalId' => $unknown->transaction_ref,
            'status' => 'FutureProviderStatus',
        ], $this->headers())->assertOk();
        $this->assertDatabaseHas('payment_transactions', [
            'id' => $unknown->id,
            'status' => 'PENDING',
            'local_status' => 'unknown',
            'provider_status' => 'FutureProviderStatus',
            'failure_reason' => null,
        ]);
    }

    public function test_callback_recovers_provider_id_from_external_id(): void
    {
        $transaction = $this->transaction(['gateway_transaction_id' => null]);

        $this->postJson('/api/v1/iotec/webhook', [
            'id' => 'recovered-provider-id',
            'externalId' => $transaction->transaction_ref,
            'status' => 'SentToVendor',
        ], $this->headers())->assertOk();

        $this->assertDatabaseHas('payment_transactions', [
            'id' => $transaction->id,
            'gateway_transaction_id' => 'recovered-provider-id',
            'local_status' => 'processing',
        ]);
    }

    public function test_mismatched_provider_and_external_ids_are_rejected(): void
    {
        $first = $this->transaction();
        $second = $this->transaction();

        $this->postJson('/api/v1/iotec/webhook', [
            'id' => $first->gateway_transaction_id,
            'externalId' => $second->transaction_ref,
            'status' => 'Success',
        ], $this->headers())->assertStatus(409);

        $this->assertSame('PENDING', $first->fresh()->status);
        $this->assertSame('PENDING', $second->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_malformed_collection_payload_is_rejected(): void
    {
        $this->call('POST', '/api/v1/iotec/webhook', [], [], [], [
            'HTTP_X_NARABOX_IOTEC_TOKEN' => self::TOKEN,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], '{broken-json')->assertStatus(400);

        $this->postJson('/api/v1/iotec/webhook', ['status' => 'Success'], $this->headers())
            ->assertStatus(400);
    }

    public function test_card_collection_uses_collection_route_and_card_specific_status_copy(): void
    {
        $transaction = $this->transaction(['provider_code' => 'IOTEC_CARD']);

        $this->postJson('/api/v1/iotec/webhook', [
            'id' => $transaction->gateway_transaction_id,
            'externalId' => $transaction->transaction_ref,
            'status' => 'SentToVendor',
            'vendor' => 'Visa',
        ], $this->headers())->assertOk();

        $status = app(PaymentLifecycleService::class)->clientStatus($transaction->fresh('paymentGateway'));
        $this->assertSame('processing', $status['state']);
        $this->assertStringContainsString('card payment', $status['message']);
    }

    public function test_disbursement_callback_is_isolated_from_collection_fulfillment(): void
    {
        $payment = $this->transaction();
        $withdrawal = CreatorWithdrawalRequest::create([
            'user_id' => $payment->user_id,
            'beneficiary_type' => 'creator',
            'amount' => 1000,
            'amount_minor' => 1000,
            'currency' => 'UGX',
            'status' => CreatorWithdrawalRequest::STATUS_PROCESSING,
            'reference' => 'WDR-WEBHOOK-'.uniqid(),
            'requested_at' => now(),
            'gateway_used' => 'iotec',
            'gateway_reference' => 'payout-provider-id',
        ]);

        $payload = [
            'id' => $withdrawal->gateway_reference,
            'externalId' => $withdrawal->reference,
            'status' => 'SentToVendor',
        ];
        $this->postJson('/api/v1/iotec/disbursement-webhook', $payload)
            ->assertUnauthorized();
        $this->postJson('/api/v1/iotec/webhook', $payload, $this->headers())
            ->assertStatus(202)
            ->assertJsonPath('matched', false);
        $this->postJson('/api/v1/iotec/disbursement-webhook', $payload, $this->headers())
            ->assertOk()
            ->assertJsonPath('matched', true);

        $this->assertSame('SentToVendor', $withdrawal->fresh()->provider_status);
        $this->assertSame('PENDING', $payment->fresh()->status);
        $this->assertDatabaseHas('creator_payout_attempts', [
            'withdrawal_request_id' => $withdrawal->id,
            'gateway' => 'iotec',
            'status' => 'callback',
        ]);

        $withdrawal->update([
            'status' => CreatorWithdrawalRequest::STATUS_PAID,
            'provider_status' => 'Success',
        ]);
        $this->postJson('/api/v1/iotec/disbursement-webhook', [
            ...$payload,
            'status' => 'Failed',
        ], $this->headers())->assertOk();
        $this->assertSame(CreatorWithdrawalRequest::STATUS_PAID, $withdrawal->fresh()->status);
    }
}
