<?php

namespace App\Services;

use App\Models\CreatorPayoutMethod;
use App\Models\CreatorWithdrawalRequest;
use App\Models\Partner;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PartnerWithdrawalService
{
    public function __construct(
        private readonly PartnerWalletService $wallets,
        private readonly WithdrawalPolicyService $policy,
        private readonly CreatorAuditService $audit,
        private readonly CreatorCommunicationService $communications
    )
    {
    }

    public function requestWithdrawal(
        User $user,
        Partner $partner,
        CreatorPayoutMethod $payoutMethod,
        int|string|float $amount,
        ?string $idempotencyKey = null
    ): CreatorWithdrawalRequest {
        $amountMinor = MoneyService::toMinor($amount);
        $settings = $this->policy->settings();
        if (! $settings->withdrawalsEnabledFor('partner')) {
            throw ValidationException::withMessages(['amount' => ['Partner withdrawals are currently disabled.']]);
        }
        if (! $partner->isActiveAt()) {
            throw ValidationException::withMessages(['amount' => ['Partner withdrawals are unavailable for this account.']]);
        }
        $minimum = max((int) ($partner->minimum_payout_minor ?? 0), $settings->withdrawalMinimumMinor('partner'));
        $maximum = $settings->withdrawalMaximumMinor('partner');
        if ($amountMinor < $minimum) {
            throw ValidationException::withMessages(['amount' => ["Minimum partner payout is {$minimum} UGX."]]);
        }
        if ($maximum !== null && $amountMinor > $maximum) {
            throw ValidationException::withMessages(['amount' => ["Maximum partner payout is {$maximum} UGX."]]);
        }
        if ($payoutMethod->user_id !== $user->id || ! in_array($payoutMethod->method_type, ['mobile_money', 'bank'], true)) {
            throw ValidationException::withMessages(['payout_method_id' => ['Use a valid payout method belonging to your account.']]);
        }
        if ($payoutMethod->method_type === 'mobile_money'
            && ! IoTeCService::validatePhone((string) $payoutMethod->destination('phone_number'))) {
            throw ValidationException::withMessages(['payout_method_id' => ['The saved mobile-money number is not valid. Update it before withdrawing.']]);
        }
        if ($payoutMethod->withdrawal_hold_until?->isFuture()) {
            throw ValidationException::withMessages(['payout_method_id' => ['Withdrawals are temporarily held after payout-detail changes.']]);
        }

        $idempotencyKey = $idempotencyKey ?: 'partner-withdrawal-request:'.$user->id.':'.Str::uuid();
        $existing = CreatorWithdrawalRequest::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $existing;
        }

        $pending = CreatorWithdrawalRequest::query()
            ->where('user_id', $user->id)
            ->where('beneficiary_type', 'partner')
            ->whereIn('status', [
                CreatorWithdrawalRequest::STATUS_PENDING,
                CreatorWithdrawalRequest::STATUS_UNDER_REVIEW,
                CreatorWithdrawalRequest::STATUS_APPROVED,
                CreatorWithdrawalRequest::STATUS_PROCESSING,
            ])
            ->count();
        if ($pending >= max(1, (int) ($settings->maximum_pending_withdrawals ?? 1))) {
            throw ValidationException::withMessages(['amount' => ['You already have a partner payout in progress.']]);
        }

        $cooldown = max(0, (int) ($settings->withdrawal_cooldown_minutes ?? 0));
        if ($cooldown > 0 && CreatorWithdrawalRequest::query()
            ->where('user_id', $user->id)
            ->where('beneficiary_type', 'partner')
            ->whereIn('status', [CreatorWithdrawalRequest::STATUS_PAID, CreatorWithdrawalRequest::STATUS_FAILED, CreatorWithdrawalRequest::STATUS_REJECTED])
            ->where('processed_at', '>=', now()->subMinutes($cooldown))
            ->exists()) {
            throw ValidationException::withMessages(['amount' => ['Please wait before making another partner withdrawal.']]);
        }

        $balance = $this->wallets->balances($user);
        if ($amountMinor > $balance['available_minor']) {
            throw ValidationException::withMessages(['amount' => ['Insufficient available partner balance.']]);
        }

        $calculation = $this->policy->calculate($amountMinor, 'partner');
        if ($calculation['net_amount_minor'] <= 0) {
            throw ValidationException::withMessages(['amount' => ['The withdrawal fee leaves no amount to pay out.']]);
        }
        $snapshot = $this->policy->snapshot($payoutMethod);

        return DB::transaction(function () use ($user, $payoutMethod, $amountMinor, $idempotencyKey, $calculation, $snapshot): CreatorWithdrawalRequest {
            $reference = 'PWR-'.strtoupper(Str::random(12));
            $request = CreatorWithdrawalRequest::create([
                'user_id' => $user->id,
                'beneficiary_type' => 'partner',
                'payout_method_id' => $payoutMethod->id,
                'amount' => MoneyService::fromMinor($amountMinor),
                'amount_minor' => $amountMinor,
                'currency' => 'UGX',
                'status' => CreatorWithdrawalRequest::STATUS_PENDING,
                'reference' => $reference,
                'idempotency_key' => $idempotencyKey,
                'requested_at' => now(),
                ...$calculation,
                'payout_snapshot' => $snapshot,
            ]);
            $this->wallets->reserve($user, $amountMinor, $reference);
            $this->audit->record('partner.withdrawal_requested', $user, $user, $request, [], [
                'amount_minor' => $amountMinor,
                'fee_amount_minor' => $calculation['fee_amount_minor'],
                'net_amount_minor' => $calculation['net_amount_minor'],
            ]);
            $message = "Your partner withdrawal {$reference} is awaiting administrator review.";
            $this->communications->notify(
                $user,
                "partner-withdrawal:{$request->id}:requested",
                'creator_withdrawal_requested',
                'Withdrawal request received',
                $message,
                '/partner/payouts',
                ['message' => $message],
                'partner_payout'
            );

            return $request;
        });
    }
}
