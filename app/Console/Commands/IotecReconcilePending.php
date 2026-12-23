<?php

namespace App\Console\Commands;

use App\Jobs\ReconcilePaymentTransaction;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use Illuminate\Console\Command;

class IotecReconcilePending extends Command
{
    protected $signature = 'iotec:reconcile-pending {--minutes=10} {--limit=250}';

    protected $description = 'Reconcile pending ioTec Pay transactions (check status and finalize)';

    public function handle(): int
    {
        $gateway = PaymentGateway::where('slug', 'iotec')->first();
        if (! $gateway) {
            $this->warn('ioTec gateway not found.');

            return self::SUCCESS;
        }

        $cutoff = now();
        $transactions = PaymentTransaction::where('payment_gateway_id', $gateway->id)
            ->where('status', 'PENDING')
            ->where(function ($query) use ($cutoff): void {
                $query->whereNull('next_reconciliation_at')
                    ->orWhere('next_reconciliation_at', '<=', $cutoff);
            })
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        if ($transactions->isEmpty()) {
            return self::SUCCESS;
        }

        foreach ($transactions as $transactionId) {
            // The job owns its priority connection and queue. Do not send
            // payment recovery work to the legacy default backlog.
            ReconcilePaymentTransaction::dispatch((int) $transactionId);
        }

        $this->info("Queued {$transactions->count()} ioTec transaction(s) for reconciliation.");

        return self::SUCCESS;
    }
}
