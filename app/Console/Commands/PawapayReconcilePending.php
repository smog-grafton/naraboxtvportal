<?php

namespace App\Console\Commands;

use App\Jobs\ReconcilePawaPayTransaction;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use Illuminate\Console\Command;

class PawapayReconcilePending extends Command
{
    protected $signature = 'pawapay:reconcile-pending {--minutes=5} {--limit=250}';

    protected $description = 'Queue stale pending PawaPay deposits for priority reconciliation';

    public function handle(): int
    {
        $minutes = (int) $this->option('minutes');
        $gateway = PaymentGateway::query()->where('slug', 'pawapay')->first();
        if (! $gateway) {
            $this->warn('PawaPay gateway not found.');

            return self::SUCCESS;
        }

        $cutoff = now()->subMinutes($minutes);
        $transactionIds = PaymentTransaction::query()
            ->where('payment_gateway_id', $gateway->id)
            ->where('status', 'PENDING')
            ->where('created_at', '<=', $cutoff)
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        if ($transactionIds->isEmpty()) {
            return self::SUCCESS;
        }

        foreach ($transactionIds as $transactionId) {
            ReconcilePawaPayTransaction::dispatch((int) $transactionId);
        }

        $this->info("Queued {$transactionIds->count()} PawaPay transaction(s) for reconciliation.");

        return self::SUCCESS;
    }
}
