<?php

namespace App\Jobs;

use App\Models\PaymentTransaction;
use App\Services\PendingPaymentResolverService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class ReconcilePawaPayTransaction implements ShouldQueue, \Illuminate\Contracts\Queue\ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 60;

    public int $uniqueFor = 600;

    public function uniqueId(): string
    {
        return (string) $this->transactionId;
    }

    public function __construct(public int $transactionId)
    {
        $this->onConnection((string) config('queue.priorities.connections.payments', 'database-payments'));
        $this->onQueue((string) config('queue.priorities.payments', 'critical-payments'));
    }

    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(PendingPaymentResolverService $resolver): void
    {
        $lock = Cache::lock('payment:reconcile:pawapay:'.$this->transactionId, 90);
        if (! $lock->get()) {
            return;
        }

        try {
            $transaction = PaymentTransaction::query()
                ->with('paymentGateway')
                ->find($this->transactionId);

            if (! $transaction
                || $transaction->status !== 'PENDING'
                || strtolower((string) $transaction->paymentGateway?->slug) !== 'pawapay') {
                return;
            }

            // This service validates provider responses and calls the existing
            // idempotent entitlement grant path for terminal successes.
            $resolver->resolve($transaction);
        } finally {
            optional($lock)->release();
        }
    }
}
