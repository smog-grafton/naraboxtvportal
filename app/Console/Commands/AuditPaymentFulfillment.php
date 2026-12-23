<?php

namespace App\Console\Commands;

use App\Models\PaymentTransaction;
use App\Models\SubscriptionEntitlementOperation;
use App\Models\UserPurchase;
use App\Models\UserRental;
use Illuminate\Console\Command;

/** Read-only-first audit for historical SUCCESS rows with incomplete metadata. */
class AuditPaymentFulfillment extends Command
{
    protected $signature = 'payments:audit-fulfillment
        {--dry-run : Classify only (the default and recommended mode)}
        {--apply : Backfill audit metadata for proven fulfilment only; never grant access}
        {--confirm : Required with --apply}
        {--user-id= : Limit to one user ID}
        {--transaction-id= : Limit to one transaction ID}
        {--gateway= : Gateway slug or code}
        {--type= : SUBSCRIPTION, RENT, or BUY}
        {--from= : Inclusive creation date/time}
        {--to= : Exclusive creation date/time}
        {--fulfillment-status= : Existing local fulfilment status}
        {--limit=500 : Bounded batch size}';

    protected $description = 'Classify successful payment records without re-granting historical access';

    public function handle(): int
    {
        if ($this->option('apply') && ! $this->option('confirm')) {
            $this->components->error('--apply requires --confirm. This command never replays payment fulfilment.');
            return self::INVALID;
        }

        $query = PaymentTransaction::query()
            ->with(['paymentGateway'])
            ->where('status', 'SUCCESS')
            ->when($this->option('user-id'), fn ($q, $id) => $q->where('user_id', $id))
            ->when($this->option('transaction-id'), fn ($q, $id) => $q->whereKey($id))
            ->when($this->option('type'), fn ($q, $type) => $q->where('type', strtoupper((string) $type)))
            ->when($this->option('fulfillment-status'), fn ($q, $status) => $q->where('fulfillment_status', $status))
            ->when($this->option('from'), fn ($q, $from) => $q->where('created_at', '>=', $from))
            ->when($this->option('to'), fn ($q, $to) => $q->where('created_at', '<', $to))
            ->when($this->option('gateway'), function ($q, $gateway): void {
                $q->whereHas('paymentGateway', fn ($g) => $g->where('slug', $gateway)->orWhere('code', $gateway));
            })
            ->orderBy('id')
            ->limit(max(1, min(5000, (int) $this->option('limit'))));

        $rows = [];
        $totals = [];
        foreach ($query->get() as $transaction) {
            [$classification, $evidence] = $this->classify($transaction);
            $totals[$classification] = ($totals[$classification] ?? 0) + 1;
            $rows[] = [$transaction->id, $transaction->user_id, $transaction->type, $transaction->transaction_ref, $classification, $evidence];

            // Metadata backfill is deliberately limited to proven evidence and
            // uses the audit moment, not an invented access_granted_at value.
            if ($this->option('apply') && $classification === 'FULFILMENT_CONFIRMED') {
                $meta = $transaction->meta ?? [];
                if (! data_get($meta, 'historical_fulfillment_audit.classified_at')) {
                    $meta['historical_fulfillment_audit'] = [
                        'classification' => $classification,
                        'evidence' => $evidence,
                        'classified_at' => now()->toIso8601String(),
                        'source' => 'payments:audit-fulfillment',
                    ];
                    $transaction->update(['meta' => $meta]);
                }
            }
        }

        $this->table(['ID', 'User', 'Type', 'Reference', 'Classification', 'Evidence'], $rows);
        $this->line(json_encode(['mode' => $this->option('apply') ? 'apply-metadata-only' : 'dry-run', 'totals' => $totals], JSON_PRETTY_PRINT));
        return self::SUCCESS;
    }

    /** @return array{string, string} */
    private function classify(PaymentTransaction $transaction): array
    {
        if ($transaction->fulfillment_status === 'requires_review') {
            return ['DUPLICATE_DEBIT_REQUIRING_REVIEW', 'The local lifecycle explicitly requires a customer resolution.'];
        }
        if ($transaction->access_granted_at) {
            return ['FULFILMENT_CONFIRMED', 'access_granted_at is present.'];
        }
        if ($transaction->type === 'SUBSCRIPTION') {
            if (SubscriptionEntitlementOperation::query()->where('payment_transaction_id', $transaction->id)->exists()) {
                return ['FULFILMENT_CONFIRMED', 'A durable subscription entitlement operation references this payment.'];
            }
            return ['CONFIRMED_SUCCESS_UNFULFILLED', 'No immutable payment-to-entitlement operation exists.'];
        }
        if ($transaction->type === 'RENT') {
            $found = UserRental::query()->where('transaction_id', $transaction->id)->exists();
            return $found
                ? ['FULFILMENT_CONFIRMED', 'A rental references this payment.']
                : ['HISTORICAL_FULFILMENT_LIKELY_NOT_PROVABLE', 'No direct rental link exists; do not replay automatically.'];
        }
        if ($transaction->type === 'BUY') {
            $found = UserPurchase::query()->where('transaction_id', $transaction->id)->exists();
            return $found
                ? ['FULFILMENT_CONFIRMED', 'A purchase references this payment.']
                : ['HISTORICAL_FULFILMENT_LIKELY_NOT_PROVABLE', 'No direct purchase link exists; do not replay automatically.'];
        }
        return ['REQUIRES_ADMINISTRATIVE_REVIEW', 'Unsupported transaction type.'];
    }
}
