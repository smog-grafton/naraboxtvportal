<?php

namespace App\Services;

use App\Events\PaymentSucceeded;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\UserPurchase;
use App\Models\UserRental;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentApprovalService
{
    /** Grant the value of one already-verified financial transaction once. */
    public static function grantAccess(PaymentTransaction $transaction): void
    {
        static::grantAccessForTransaction($transaction, false);
    }

    private static function grantAccessForTransaction(PaymentTransaction $transaction, bool $skipTransactionUpdate = false): void
    {
        DB::transaction(function () use ($transaction, $skipTransactionUpdate): void {
            $payment = PaymentTransaction::query()
                ->with(['user', 'transactionable', 'subscriptionPlan', 'paymentGateway'])
                ->lockForUpdate()
                ->findOrFail($transaction->id);

            // Delivery is idempotent at the financial transaction, not at an
            // unrelated retry relationship. Two provider debits must retain two
            // customer resolutions even if one was originally a retry.
            if ($payment->access_granted_at || in_array($payment->fulfillment_status, ['duplicate', 'requires_review'], true)) {
                return;
            }

            $granted = true;
            if ($payment->type === 'RENT' && $payment->transactionable) {
                $existing = UserRental::query()
                    ->where('user_id', $payment->user_id)
                    ->where('rentable_type', $payment->transactionable::class)
                    ->where('rentable_id', $payment->transactionable->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    $base = $existing->expires_at?->gt(now()) ? $existing->expires_at->copy() : now();
                    $existing->update(['expires_at' => $base->addDays(30)]);
                } else {
                    UserRental::create([
                        'user_id' => $payment->user_id,
                        'rentable_type' => $payment->transactionable::class,
                        'rentable_id' => $payment->transactionable->id,
                        'transaction_id' => $payment->id,
                        'rented_at' => now(),
                        'expires_at' => now()->addDays(30),
                        'is_active' => true,
                    ]);
                }
            } elseif ($payment->type === 'BUY' && $payment->transactionable) {
                $existing = UserPurchase::query()
                    ->where('user_id', $payment->user_id)
                    ->where('purchasable_type', $payment->transactionable::class)
                    ->where('purchasable_id', $payment->transactionable->id)
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    // A second independent permanent-purchase debit cannot be
                    // silently called fulfilled. Preserve the financial record
                    // and route it to an explicit refund/compensation review.
                    $payment->update([
                        'fulfillment_status' => 'requires_review',
                        'notes' => trim(($payment->notes ? $payment->notes."\n" : '')
                            .'Successful duplicate permanent purchase requires customer resolution.'),
                        'meta' => array_merge($payment->meta ?? [], [
                            'duplicate_charge_review_required' => true,
                            'duplicate_charge_reviewed_at' => null,
                        ]),
                    ]);
                    return;
                }
                UserPurchase::create([
                    'user_id' => $payment->user_id,
                    'purchasable_type' => $payment->transactionable::class,
                    'purchasable_id' => $payment->transactionable->id,
                    'transaction_id' => $payment->id,
                    'purchased_at' => now(),
                ]);
            } elseif ($payment->type === 'SUBSCRIPTION' && $payment->subscriptionPlan) {
                app(SubscriptionEntitlementService::class)->fulfilPaidPayment($payment);
            } else {
                $granted = false;
                $payment->update([
                    'fulfillment_status' => 'requires_review',
                    'notes' => trim(($payment->notes ? $payment->notes."\n" : '')
                        .'Successful payment has no resolvable entitlement target.'),
                ]);
            }

            if (! $granted) {
                return;
            }

            $payment->update(array_filter([
                'status' => $skipTransactionUpdate ? null : 'SUCCESS',
                'access_granted_at' => now(),
                'fulfillment_status' => 'granted',
            ], static fn ($value) => $value !== null));

            app(PartnerBenefitService::class)->markPaymentBenefitRedeemed($payment);
            app(RevenueAllocationService::class)->allocateFromTransaction($payment);

            $eventPayment = $payment->fresh(['user', 'subscriptionPlan', 'transactionable', 'paymentGateway']);
            DB::afterCommit(function () use ($eventPayment): void {
                try {
                    event(new PaymentSucceeded($eventPayment));
                } catch (\Throwable $exception) {
                    Log::error('payment.success_communication_failed', [
                        'transaction_id' => $eventPayment->id,
                        'error' => $exception->getMessage(),
                    ]);
                }
            });
        }, 3);
    }

    /** A verified manual payment remains a real financial transaction workflow. */
    public static function approvePayment(Payment $payment): void
    {
        $transaction = $payment->transaction;
        if (! $transaction) {
            return;
        }
        static::grantAccessForTransaction($transaction, $transaction->status === 'SUCCESS');
        $payment->update([
            'status' => 'APPROVED',
            'approved_by' => auth()->id(),
            'approved_at' => now(),
        ]);
    }

    public static function approveTransaction(PaymentTransaction $transaction): void
    {
        $payment = $transaction->payment;
        if ($payment && $payment->status !== 'APPROVED') {
            $payment->update([
                'status' => 'APPROVED',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ]);
        }
        static::grantAccessForTransaction($transaction, $transaction->status === 'SUCCESS');
    }
}
