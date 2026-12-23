<?php

namespace App\Services;

use App\Models\FinancialSetting;
use App\Models\Partner;
use App\Models\PartnerCampaign;
use App\Models\PartnerCommissionOverride;
use App\Models\PartnerEarning;
use App\Models\PaymentTransaction;
use Carbon\CarbonInterface;

/**
 * The one place that says which payments pay a partner, and at what rate.
 * Payment allocation, the admin preview and the partner portal all read it,
 * so the terms a partner sees cannot drift from what they are paid.
 */
class PartnerCommissionPolicy
{
    public const FIRST_PAYMENT = 'first_payment';

    public const ALL_PAYMENTS = 'all_payments';

    public const TYPES = ['SUBSCRIPTION', 'RENT', 'BUY'];

    public function scopeFor(Partner $partner): string
    {
        $scope = $partner->commission_scope
            ?: FinancialSetting::current()?->partner_commission_scope
            ?: self::FIRST_PAYMENT;

        return $scope === self::ALL_PAYMENTS ? self::ALL_PAYMENTS : self::FIRST_PAYMENT;
    }

    /** Payments started before this moment keep the earlier every-payment rule. */
    public function firstPaymentFrom(): ?CarbonInterface
    {
        return FinancialSetting::current()?->partner_first_payment_from;
    }

    public function paysFor(Partner $partner, PaymentTransaction $transaction): bool
    {
        if ($this->scopeFor($partner) === self::ALL_PAYMENTS) {
            return true;
        }

        $from = $this->firstPaymentFrom();
        if ($from && $transaction->created_at && $transaction->created_at->lt($from)) {
            return true;
        }

        return $this->isFirstPayment($transaction);
    }

    /**
     * True for the viewer's first successful payment of any kind. The second
     * check covers an older payment that is confirmed late, after a newer one
     * has already paid a commission.
     */
    public function isFirstPayment(PaymentTransaction $transaction): bool
    {
        $paidEarlier = PaymentTransaction::query()
            ->where('user_id', $transaction->user_id)
            ->whereKeyNot($transaction->getKey())
            ->where('status', 'SUCCESS')
            ->where('amount', '>', 0)
            ->where(function ($query) use ($transaction): void {
                $query->where('created_at', '<', $transaction->created_at)
                    ->orWhere(fn ($query) => $query
                        ->where('created_at', $transaction->created_at)
                        ->where('id', '<', $transaction->getKey()));
            })
            ->exists();
        if ($paidEarlier) {
            return false;
        }

        return ! PartnerEarning::query()
            ->where('viewer_user_id', $transaction->user_id)
            ->where('transaction_id', '!=', $transaction->getKey())
            ->whereNotIn('status', ['reversed'])
            ->exists();
    }

    /**
     * What the partner portal shows. The internal reason for a change stays in
     * the admin panel; the rate, the dates and any note to the partner do not.
     *
     * @return array<string, mixed>
     */
    public function describe(Partner $partner): array
    {
        $settings = FinancialSetting::current();
        $change = $partner->rateChangeAt('SUBSCRIPTION')
            ?? $partner->rateChangeAt('RENT')
            ?? $partner->rateChangeAt('BUY');
        $scope = $this->scopeFor($partner);

        return [
            'rate_bps' => $partner->rateFor('SUBSCRIPTION'),
            'standard_rate_bps' => (int) $partner->default_commission_bps,
            'rates' => collect(self::TYPES)->map(fn (string $type): array => [
                'type' => $type,
                'rate_bps' => $partner->rateFor($type),
                'standard_rate_bps' => $partner->standardRateFor($type),
            ])->all(),
            'change' => $change ? $this->formatChange($change) : null,
            'history' => $partner->commissionOverrides()
                ->where('status', '!=', 'cancelled')
                ->where('starts_at', '<=', now())
                ->latest('starts_at')->latest('id')->limit(20)->get()
                ->map(fn (PartnerCommissionOverride $row): array => $this->formatChange($row))->all(),
            'scope' => $scope,
            'scope_from' => $scope === self::FIRST_PAYMENT
                ? $this->firstPaymentFrom()?->toIso8601String()
                : null,
            'window_days' => (int) $partner->commission_duration_days,
            'payout_hold_days' => (int) $partner->payout_hold_days,
            'under_review_since' => $partner->earnings_review_at?->toIso8601String(),
            'inactive_rule' => $settings?->partner_inactive_after_days && $settings->partner_inactive_rate_bps !== null
                ? [
                    'after_days' => (int) $settings->partner_inactive_after_days,
                    'rate_bps' => (int) $settings->partner_inactive_rate_bps,
                ] : null,
        ];
    }

    public function campaignRate(Partner $partner, PartnerCampaign $campaign): int
    {
        return $partner->rateFor('SUBSCRIPTION', $campaign);
    }

    /** @return array<string, mixed> */
    private function formatChange(PartnerCommissionOverride $change): array
    {
        return [
            'id' => $change->id,
            'kind' => $change->kind,
            'rate_bps' => (int) $change->percentage_bps,
            'transaction_type' => $change->transaction_type,
            'state' => $change->state(),
            'starts_at' => $change->starts_at?->toIso8601String(),
            'ends_at' => ($change->ended_at ?? $change->ends_at)?->toIso8601String(),
            'note' => $change->partner_note,
        ];
    }
}
