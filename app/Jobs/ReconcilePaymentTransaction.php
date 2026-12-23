<?php

namespace App\Jobs;

use App\Models\PaymentTransaction;
use App\Services\IoTeCService;
use App\Services\PaymentApprovalService;
use App\Services\PaymentLifecycleService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ReconcilePaymentTransaction implements ShouldQueue, \Illuminate\Contracts\Queue\ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 120;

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
        return [10, 30, 120];
    }

    public function handle(PaymentLifecycleService $lifecycle): void
    {
        $lock = Cache::lock('payment:reconcile:'.$this->transactionId, 120);
        if (! $lock->get()) {
            return;
        }

        try {
            $transaction = PaymentTransaction::with('paymentGateway')->find($this->transactionId);
            if (! $transaction || ! $transaction->paymentGateway || $transaction->status !== 'PENDING') {
                if ($transaction?->status === 'SUCCESS' && $transaction->fulfillment_status === 'pending') {
                    PaymentApprovalService::grantAccess($transaction);
                }

                return;
            }

            // The status endpoint can dispatch this job synchronously. Re-check the
            // due time after acquiring the lock so overlapping browser polls do not
            // issue duplicate provider requests after the first one reschedules it.
            if ($transaction->next_reconciliation_at?->isFuture()) {
                return;
            }

            $gateway = $transaction->paymentGateway;
            if (strtolower((string) $gateway->slug) !== 'iotec') {
                return;
            }

            $service = new IoTeCService($gateway);
            $result = $transaction->gateway_transaction_id
                ? $service->getStatus($transaction->gateway_transaction_id)
                : ($transaction->external_reference
                    ? $service->getStatusByExternalId($transaction->external_reference)
                    : ['normalized' => 'unknown', 'error' => 'No provider or external reference is available']);

            $updated = $lifecycle->recordProviderResponse($transaction, $result);
            if ($updated->status !== 'PENDING') {
                return;
            }

            // The scheduler is the sole fallback producer. next_reconciliation_at
            // controls when it becomes due; no second self-dispatch chain.
        } catch (\Throwable $exception) {
            Log::warning('payment.reconciliation.failed', [
                'transaction_id' => $this->transactionId,
                'error' => $exception->getMessage(),
            ]);
            throw $exception;
        } finally {
            optional($lock)->release();
        }
    }
}
