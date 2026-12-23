<?php

namespace Tests\Feature;

use App\Jobs\ReconcilePawaPayTransaction;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PawaPayQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_stale_pawapay_transactions_are_dispatched_to_the_priority_queue(): void
    {
        Queue::fake();

        $gateway = PaymentGateway::create([
            'name' => 'PawaPay',
            'slug' => 'pawapay',
            'code' => 'pawapay',
            'type' => 'AUTOMATIC',
            'display_name' => 'PawaPay',
            'is_active' => true,
            'config' => [],
        ]);
        $user = User::factory()->create();
        $transaction = PaymentTransaction::create([
            'user_id' => $user->id,
            'payment_gateway_id' => $gateway->id,
            'gateway_code' => 'pawapay',
            'type' => 'SUBSCRIPTION',
            'transaction_ref' => 'NBX-PAWA-'.uniqid(),
            'external_reference' => 'deposit-'.uniqid(),
            'amount' => 1000,
            'status' => 'PENDING',
            'local_status' => 'waiting',
            'fulfillment_status' => 'pending',
        ]);
        $transaction->timestamps = false;
        $transaction->forceFill([
            'created_at' => now()->subMinutes(6),
            'updated_at' => now()->subMinutes(6),
        ])->save();

        $this->artisan('pawapay:reconcile-pending', ['--minutes' => 5, '--limit' => 10])
            ->assertSuccessful();

        Queue::assertPushed(ReconcilePawaPayTransaction::class, function (ReconcilePawaPayTransaction $job) use ($transaction): bool {
            return $job->transactionId === $transaction->id
                && $job->queue === config('queue.priorities.payments')
                && $job->connection === config('queue.priorities.connections.payments');
        });
    }
}
