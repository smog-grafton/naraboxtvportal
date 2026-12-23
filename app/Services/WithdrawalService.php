<?php

namespace App\Services;

use App\Models\CreatorPayoutAttempt;
use App\Models\CreatorPayoutMethod;
use App\Models\CreatorPayoutOption;
use App\Models\CreatorWithdrawalRequest;
use App\Models\FinancialSetting;
use App\Models\PaymentGateway;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WithdrawalService
{
    public function __construct(
        private readonly CreatorWalletService $wallets,
        private readonly CreatorAccessService $access,
        private readonly IoTeCService $iotecService,
        private readonly CreatorAuditService $audit,
        private readonly CreatorCommunicationService $communications,
        private readonly PartnerWalletService $partnerWallets,
        private readonly WithdrawalPolicyService $policy
    ) {}

    public function requestWithdrawal(
        User $user,
        CreatorPayoutMethod $payoutMethod,
        int|string|float $amount,
        ?string $idempotencyKey = null
    ): CreatorWithdrawalRequest {
        if (! $this->access->canWithdraw($user)) {
            throw ValidationException::withMessages([
                'withdrawal' => ['Identity verification, monetization and withdrawal permission are required.'],
            ]);
        }

        $settings = $this->policy->settings();
        if (! $settings->withdrawalsEnabledFor('creator')) {
            throw ValidationException::withMessages(['amount' => ['Creator withdrawals are currently disabled.']]);
        }

        $amountMinor = MoneyService::toMinor($amount);
        $min = $settings->withdrawalMinimumMinor('creator');
        $max = $settings->withdrawalMaximumMinor('creator');
        if ($amountMinor < $min || ($max !== null && $amountMinor > $max)) {
            throw ValidationException::withMessages([
                'amount' => [$max
                    ? "Withdrawal must be between {$min} and {$max} UGX."
                    : "Minimum withdrawal amount is {$min} UGX."],
            ]);
        }

        if ($payoutMethod->user_id !== $user->id || ! in_array($payoutMethod->method_type, ['mobile_money', 'bank'], true)) {
            throw ValidationException::withMessages([
                'payout_method_id' => ['Use a valid payout method belonging to your account.'],
            ]);
        }
        if ($payoutMethod->method_type === 'mobile_money'
            && ! IoTeCService::validatePhone((string) $payoutMethod->destination('phone_number'))) {
            throw ValidationException::withMessages([
                'payout_method_id' => ['The saved mobile-money number is not valid. Update it before withdrawing.'],
            ]);
        }
        if ($payoutMethod->withdrawal_hold_until?->isFuture()) {
            throw ValidationException::withMessages([
                'payout_method_id' => ['Withdrawals are temporarily held after payout-detail changes.'],
            ]);
        }

        $idempotencyKey = $idempotencyKey ?: 'withdrawal-request:'.$user->id.':'.Str::uuid();
        $existing = CreatorWithdrawalRequest::where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $existing;
        }

        $hasPending = CreatorWithdrawalRequest::where('user_id', $user->id)
            ->where('beneficiary_type', 'creator')
            ->whereIn('status', [
                CreatorWithdrawalRequest::STATUS_PENDING,
                CreatorWithdrawalRequest::STATUS_UNDER_REVIEW,
                CreatorWithdrawalRequest::STATUS_APPROVED,
                CreatorWithdrawalRequest::STATUS_PROCESSING,
            ])
            ->count();
        if ($hasPending >= max(1, (int) ($settings->maximum_pending_withdrawals ?? 1))) {
            throw ValidationException::withMessages(['amount' => ['You already have a withdrawal in progress.']]);
        }

        $cooldown = max(0, (int) ($settings->withdrawal_cooldown_minutes ?? 0));
        if ($cooldown > 0 && CreatorWithdrawalRequest::where('user_id', $user->id)
            ->where('beneficiary_type', 'creator')
            ->whereIn('status', [CreatorWithdrawalRequest::STATUS_PAID, CreatorWithdrawalRequest::STATUS_FAILED, CreatorWithdrawalRequest::STATUS_REJECTED])
            ->where('processed_at', '>=', now()->subMinutes($cooldown))
            ->exists()) {
            throw ValidationException::withMessages(['amount' => ['Please wait before making another creator withdrawal.']]);
        }

        $this->enforcePeriodLimits($user, $amountMinor, $settings);

        $calculation = $this->policy->calculate($amountMinor, 'creator');
        if ($calculation['net_amount_minor'] <= 0) {
            throw ValidationException::withMessages(['amount' => ['The withdrawal fee leaves no amount to pay out.']]);
        }
        $snapshot = $this->policy->snapshot($payoutMethod);

        return DB::transaction(function () use ($user, $payoutMethod, $amountMinor, $idempotencyKey, $calculation, $snapshot) {
            $reference = 'WDR-'.strtoupper(Str::random(12));
            $request = CreatorWithdrawalRequest::create([
                'user_id' => $user->id,
                'beneficiary_type' => 'creator',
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
            $this->audit->record('creator.withdrawal_requested', $user, $user, $request, [], [
                'amount_minor' => $amountMinor,
                'currency' => 'UGX',
                'payout_method_id' => $payoutMethod->id,
            ]);
            $message = "Your withdrawal {$reference} is awaiting administrator review.";
            $this->communications->notify(
                $user,
                "creator-withdrawal:{$request->id}:requested",
                'creator_withdrawal_requested',
                'Withdrawal request received',
                $message,
                '/creator/finance/withdraw',
                ['message' => $message],
                'creator_payout'
            );

            return $request;
        });
    }

    public function approve(CreatorWithdrawalRequest $request, User $adminUser): void
    {
        if (! $adminUser->isAdmin()) {
            throw ValidationException::withMessages(['approval' => ['Only administrators may approve withdrawals.']]);
        }
        DB::transaction(function () use ($request, $adminUser): void {
            $locked = CreatorWithdrawalRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! in_array($locked->status, [
                CreatorWithdrawalRequest::STATUS_PENDING,
                CreatorWithdrawalRequest::STATUS_UNDER_REVIEW,
            ], true)) {
                return;
            }
            $locked->update([
                'status' => CreatorWithdrawalRequest::STATUS_APPROVED,
                'approved_by' => $adminUser->id,
                'approved_at' => now(),
            ]);
        });
        $request->refresh();
        $this->audit->record($request->isPartnerWithdrawal() ? 'partner.withdrawal_approved' : 'creator.withdrawal_approved', $adminUser, $request->user, $request);
        $message = "Your withdrawal {$request->reference} was approved and is ready for processing.";
        $this->communications->notify(
            $request->user,
            ($request->isPartnerWithdrawal() ? 'partner' : 'creator')."-withdrawal:{$request->id}:approved",
            $request->isPartnerWithdrawal() ? 'partner_withdrawal_approved' : 'creator_withdrawal_approved',
            'Withdrawal approved',
            $message,
            $request->isPartnerWithdrawal() ? '/partner/payouts' : '/creator/finance/withdraw',
            ['message' => $message],
            'creator_payout'
        );
    }

    public function approveAndPay(CreatorWithdrawalRequest $request, User $adminUser): void
    {
        $this->approve($request, $adminUser);
        $this->process($request->fresh());
    }

    public function process(CreatorWithdrawalRequest $request): void
    {
        $request->refresh();
        if (! in_array($request->status, [CreatorWithdrawalRequest::STATUS_APPROVED, CreatorWithdrawalRequest::STATUS_PROCESSING], true)) {
            return;
        }

        $prepared = DB::transaction(function () use ($request): ?CreatorWithdrawalRequest {
            $locked = CreatorWithdrawalRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($locked->status === CreatorWithdrawalRequest::STATUS_APPROVED) {
                $locked->update([
                    'status' => CreatorWithdrawalRequest::STATUS_PROCESSING,
                    'external_id' => $locked->external_id ?: strtolower($locked->beneficiary_type).'-withdrawal-'.$locked->id.'-'.Str::uuid(),
                ]);
            } elseif ($locked->status !== CreatorWithdrawalRequest::STATUS_PROCESSING || $locked->gateway_used) {
                return null;
            } elseif (! $locked->external_id) {
                $locked->update(['external_id' => strtolower($locked->beneficiary_type).'-withdrawal-'.$locked->id.'-'.Str::uuid()]);
            }

            return $locked->fresh();
        });
        if (! $prepared) {
            return;
        }

        $request = $prepared;
        $settings = $this->policy->settings();
        $balance = $request->isPartnerWithdrawal()
            ? $this->partnerWallets->balances($request->user)
            : $this->wallets->balances($request->user);
        if ((int) ($balance['reserved_minor'] ?? 0) < $request->grossAmountMinor()) {
            $this->markFailed($request, 'Reserved wallet funds no longer cover this withdrawal.');

            return;
        }
        $snapshot = $request->payout_snapshot;
        if (! is_array($snapshot) || $snapshot === []) {
            if (! $request->payoutMethod) {
                $this->markFailed($request, 'The withdrawal has no valid payout destination.');

                return;
            }
            $snapshot = $this->policy->snapshot($request->payoutMethod);
        }
        $iotec = CreatorPayoutOption::query()->where('key', 'iotec')->first();
        $automaticAvailable = $iotec
            ? (bool) $iotec->is_enabled && ((bool) $iotec->is_configured || $this->iotec()->isConfigured())
            : $this->iotec()->isConfigured();
        if ($settings->auto_payout_enabled
            && $settings?->iotec_disbursement_enabled
            && $automaticAvailable) {
            $request->update(['gateway_used' => 'iotec']);
            $this->initiateIoTec($request, $snapshot);

            return;
        }

        if (! $settings->manual_payout_enabled) {
            $this->markFailed($request, 'No enabled payout route is available. An administrator must update the payout configuration.');

            return;
        }

        $request->update(['gateway_used' => 'manual', 'provider_status' => 'awaiting_manual_confirmation']);
        CreatorPayoutAttempt::create([
            'withdrawal_request_id' => $request->id,
            'gateway' => 'manual',
            'gateway_request' => ['reference' => $request->reference],
            'gateway_response' => ['status' => 'awaiting_manual_confirmation'],
            'status' => 'pending',
            'attempted_at' => now(),
            'notes' => 'An administrator must record the external payment reference and confirm settlement.',
        ]);
        $message = "Your withdrawal {$request->reference} is being prepared for manual payout.";
        $this->communications->notify(
            $request->user,
            ($request->isPartnerWithdrawal() ? 'partner' : 'creator')."-withdrawal:{$request->id}:processing",
            $request->isPartnerWithdrawal() ? 'partner_withdrawal_processing' : 'creator_withdrawal_processing',
            'Withdrawal is processing',
            $message,
            $request->isPartnerWithdrawal() ? '/partner/payouts' : '/creator/finance/withdraw',
            ['message' => $message],
            'creator_payout'
        );
    }

    private function initiateIoTec(CreatorWithdrawalRequest $request, array $snapshot): void
    {
        $amountMinor = $request->netAmountMinor();
        if ($amountMinor < 500) {
            $this->markFailed($request, 'ioTec minimum disbursement is 500 UGX.');

            return;
        }

        if (($snapshot['method_type'] ?? null) === 'mobile_money') {
            $phone = $snapshot['phone_number'] ?? null;
            if (! $phone || ! IoTeCService::validatePhone($phone)) {
                $this->markFailed($request, 'Invalid Uganda mobile-money destination.');

                return;
            }
            $result = $this->iotec()->disburse(
                (string) $request->external_id,
                $amountMinor,
                IoTeCService::normalizePhone($phone),
                $snapshot['account_name'] ?? $request->user->name,
                "NaraBox withdrawal {$request->external_id}",
                "NaraBox payout {$request->external_id}"
            );
            $safeDestination = IoTeCService::maskPhone($phone);
        } elseif (($snapshot['method_type'] ?? null) === 'bank') {
            $accountName = $snapshot['account_name'] ?? null;
            $accountNumber = $snapshot['account_number'] ?? null;
            if (! $accountName || ! $accountNumber) {
                $this->markFailed($request, 'Invalid bank payout destination.');

                return;
            }
            $metadata = $snapshot;
            $result = $this->iotec()->bankDisburse(
                (string) $request->external_id,
                $amountMinor,
                $accountName,
                $accountNumber,
                $metadata['bank_id'] ?? null,
                $metadata['bank_code'] ?? ($metadata['bank_identification_code'] ?? null)
            );
            $safeDestination = '•••• '.substr($accountNumber, -4);
        } else {
            $this->markFailed($request, 'Unsupported payout method.');

            return;
        }

        $attempt = CreatorPayoutAttempt::create([
            'withdrawal_request_id' => $request->id,
            'gateway' => 'iotec',
            'gateway_request' => [
                'destination' => $safeDestination,
                'amount_minor' => $amountMinor,
                'currency' => 'UGX',
                'external_id' => $request->external_id,
            ],
            'gateway_response' => $result,
            'status' => isset($result['error']) ? 'failed' : 'accepted',
            'external_id' => $result['request_id'] ?? null,
            'attempted_at' => now(),
        ]);

        if (isset($result['error'])) {
            if (($result['transport_error'] ?? false) === true) {
                $request->update(['provider_status' => 'Unknown']);
                return;
            }
            $this->markFailed($request, (string) $result['error']);

            return;
        }

        // An accepted ioTec request is still processing. Only reconciliation or a
        // verified callback may move the withdrawal to paid.
        $request->update([
            'status' => CreatorWithdrawalRequest::STATUS_PROCESSING,
            'gateway_used' => 'iotec',
            'gateway_reference' => $result['request_id'],
            'provider_status' => $result['status'] ?? 'Pending',
            'meta' => array_merge($request->meta ?? [], ['payout_attempt_id' => $attempt->id]),
        ]);
        $message = "Your withdrawal {$request->reference} was accepted by the payout provider and is processing.";
        $this->communications->notify(
            $request->user,
            ($request->isPartnerWithdrawal() ? 'partner' : 'creator')."-withdrawal:{$request->id}:processing",
            $request->isPartnerWithdrawal() ? 'partner_withdrawal_processing' : 'creator_withdrawal_processing',
            'Withdrawal is processing',
            $message,
            $request->isPartnerWithdrawal() ? '/partner/payouts' : '/creator/finance/withdraw',
            ['message' => $message],
            'creator_payout'
        );
        if (($result['normalized'] ?? null) === 'success') {
            $this->confirmPaid($request->fresh(), (string) $result['request_id'], null, true);
        }
    }

    public function reconcile(CreatorWithdrawalRequest $request): CreatorWithdrawalRequest
    {
        if ($request->status !== CreatorWithdrawalRequest::STATUS_PROCESSING
            || $request->gateway_used !== 'iotec') {
            return $request;
        }

        $result = $request->external_id
            ? $this->iotec()->getDisbursementStatusByExternalId($request->external_id)
            : ['normalized' => 'unknown', 'error' => 'Withdrawal external reference is missing.'];
        if (($result['normalized'] ?? 'unknown') === 'unknown' && $request->gateway_reference) {
            $result = $this->iotec()->getDisbursementStatus($request->gateway_reference);
        }
        $request->update([
            'provider_status' => $result['status'] ?? ($result['error'] ?? 'StatusCheckFailed'),
            'last_reconciled_at' => now(),
        ]);
        $request->payoutAttempts()->create([
            'gateway' => 'iotec',
            'gateway_request' => ['status_for' => $request->external_id ?: $request->gateway_reference],
            'gateway_response' => $result,
            'status' => 'reconciliation',
            'external_id' => $request->gateway_reference ?: $request->external_id,
            'attempted_at' => now(),
        ]);

        if (($result['normalized'] ?? null) === 'success') {
            $this->confirmPaid($request, $request->gateway_reference ?: (string) $request->external_id, null, true);
        } elseif (($result['normalized'] ?? null) === 'failed') {
            $this->markFailed($request, (string) ($result['error'] ?? $result['status'] ?? 'Provider rejected the payout.'));
        }

        return $request->refresh();
    }

    public function applyProviderStatus(string $providerReference, string $status, array $payload): ?CreatorWithdrawalRequest
    {
        $request = CreatorWithdrawalRequest::query()
            ->where(function ($query) use ($providerReference): void {
                $query->where('gateway_reference', $providerReference)
                    ->orWhere('external_id', $providerReference)
                    ->orWhere('reference', $providerReference);
            })
            ->first();
        if (! $request) {
            return null;
        }

        $normalized = strtolower($status);
        if ($normalized === 'success') {
            $this->confirmPaid($request, $providerReference, null, true);
        } elseif (in_array($normalized, ['failed', 'cancelled', 'rejected', 'rolledback'], true)) {
            $this->markFailed($request, 'Provider status: '.$status);
        } else {
            $request->update(['provider_status' => $status, 'last_reconciled_at' => now()]);
        }
        $this->audit->record('creator.withdrawal_provider_callback', null, $request->user, $request, [], [
            'provider_status' => $status,
            'payload_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
        ]);

        return $request->refresh();
    }

    public function confirmPaid(
        CreatorWithdrawalRequest $request,
        string $externalReference,
        ?User $admin = null,
        bool $providerConfirmed = false
    ): void {
        if ($request->status === CreatorWithdrawalRequest::STATUS_PAID) {
            return;
        }
        if ($request->status !== CreatorWithdrawalRequest::STATUS_PROCESSING) {
            throw ValidationException::withMessages(['withdrawal' => ['Only processing withdrawals can be confirmed paid.']]);
        }
        if (! $providerConfirmed && ! $admin?->isAdmin()) {
            throw ValidationException::withMessages(['withdrawal' => ['Administrator confirmation is required.']]);
        }

        DB::transaction(function () use ($request, $externalReference, $admin, $providerConfirmed) {
            $locked = CreatorWithdrawalRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($locked->status === CreatorWithdrawalRequest::STATUS_PAID) {
                return;
            }
            $this->completeReservation($locked);
            $locked->update([
                'status' => CreatorWithdrawalRequest::STATUS_PAID,
                'processed_at' => now(),
                'provider_confirmed_at' => $providerConfirmed ? now() : null,
                'provider_status' => $providerConfirmed ? 'Success' : 'manually_confirmed',
                'gateway_reference' => $externalReference,
            ]);
            $this->audit->record('creator.withdrawal_paid', $admin, $locked->user, $locked, [], [
                'external_reference' => $externalReference,
                'provider_confirmed' => $providerConfirmed,
            ]);
            $message = "Withdrawal {$locked->reference} was confirmed paid.";
            $this->communications->notify(
                $locked->user,
                "creator-withdrawal:{$locked->id}:paid",
                'creator_withdrawal_paid',
                'Withdrawal paid',
                $message,
                $locked->isPartnerWithdrawal() ? '/partner/payouts' : '/creator/finance/withdraw',
                ['message' => $message],
                'creator_payout'
            );
        });
    }

    public function markManualPaid(CreatorWithdrawalRequest $request, array $data, User $admin): void
    {
        if (! $admin->isAdmin()) {
            throw ValidationException::withMessages(['withdrawal' => ['Only administrators may record manual payouts.']]);
        }

        $paymentAmount = MoneyService::toMinor((string) ($data['amount'] ?? $request->netAmountMinor()));
        if ($paymentAmount !== $request->netAmountMinor()) {
            throw ValidationException::withMessages([
                'amount' => ['Manual payout amount must equal the stored net payout amount.'],
            ]);
        }

        DB::transaction(function () use ($request, $data, $admin, $paymentAmount): void {
            $locked = CreatorWithdrawalRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($locked->status === CreatorWithdrawalRequest::STATUS_PAID) {
                return;
            }
            if (! in_array($locked->status, [
                CreatorWithdrawalRequest::STATUS_PENDING,
                CreatorWithdrawalRequest::STATUS_UNDER_REVIEW,
                CreatorWithdrawalRequest::STATUS_APPROVED,
                CreatorWithdrawalRequest::STATUS_PROCESSING,
            ], true)) {
                throw ValidationException::withMessages(['withdrawal' => ['This withdrawal cannot be marked manually paid.']]);
            }

            $locked->update([
                'status' => CreatorWithdrawalRequest::STATUS_PROCESSING,
                'gateway_used' => 'manual',
                'provider_status' => 'manual_paid',
                'approved_by' => $locked->approved_by ?: $admin->id,
                'approved_at' => $locked->approved_at ?: now(),
                'manual_payment_amount_minor' => $paymentAmount,
                'manual_payment_method' => $data['payment_method'] ?? 'mobile_money',
                'manual_payment_reference' => $data['external_reference'],
                'manual_paid_by' => $admin->id,
                'manual_paid_at' => $data['paid_at'] ?? now(),
                'admin_notes' => $data['notes'] ?? null,
                'meta' => array_merge($locked->meta ?? [], [
                    'manual_recipient' => $data['recipient'] ?? null,
                ]),
            ]);
            $this->completeReservation($locked);
            $locked->update([
                'status' => CreatorWithdrawalRequest::STATUS_PAID,
                'processed_at' => $data['paid_at'] ?? now(),
                'provider_confirmed_at' => null,
            ]);
            $this->audit->record('creator.withdrawal_manual_paid', $admin, $locked->user, $locked, [], [
                'payment_amount_minor' => $paymentAmount,
                'external_reference' => $data['external_reference'],
            ]);
            $message = "Withdrawal {$locked->reference} was paid manually.";
            $this->communications->notify(
                $locked->user,
                "creator-withdrawal:{$locked->id}:paid",
                'creator_withdrawal_paid',
                'Withdrawal paid',
                $message,
                $locked->isPartnerWithdrawal() ? '/partner/payouts' : '/creator/finance/withdraw',
                ['message' => $message],
                'creator_payout'
            );
        });
    }

    public function markFailed(CreatorWithdrawalRequest $request, string $reason): void
    {
        if (in_array($request->status, [
            CreatorWithdrawalRequest::STATUS_FAILED,
            CreatorWithdrawalRequest::STATUS_REJECTED,
            CreatorWithdrawalRequest::STATUS_CANCELLED,
            CreatorWithdrawalRequest::STATUS_PAID,
        ], true)) {
            return;
        }
        DB::transaction(function () use ($request, $reason) {
            $locked = CreatorWithdrawalRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (in_array($locked->status, [
                CreatorWithdrawalRequest::STATUS_FAILED,
                CreatorWithdrawalRequest::STATUS_REJECTED,
                CreatorWithdrawalRequest::STATUS_CANCELLED,
                CreatorWithdrawalRequest::STATUS_PAID,
            ], true)) {
                return;
            }

            // Re-check under the same row lock used by confirmPaid(). A delayed Failed
            // callback must never downgrade an already confirmed payout.
            $this->releaseReservation($locked);
            $locked->update([
                'status' => CreatorWithdrawalRequest::STATUS_FAILED,
                'failure_reason' => $reason,
                'processed_at' => now(),
            ]);
            $this->communications->notify(
                $locked->user,
                "creator-withdrawal:{$locked->id}:failed:".sha1($reason),
                'creator_withdrawal_failed',
                'Withdrawal needs attention',
                $reason,
                $locked->isPartnerWithdrawal() ? '/partner/payouts' : '/creator/finance/withdraw',
                ['message' => $reason],
                'creator_payout'
            );
        });
    }

    public function reject(CreatorWithdrawalRequest $request, string $reason): void
    {
        if (! in_array($request->status, [
            CreatorWithdrawalRequest::STATUS_PENDING,
            CreatorWithdrawalRequest::STATUS_UNDER_REVIEW,
            CreatorWithdrawalRequest::STATUS_APPROVED,
        ], true)) {
            return;
        }
        DB::transaction(function () use ($request, $reason) {
            $locked = CreatorWithdrawalRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! in_array($locked->status, [
                CreatorWithdrawalRequest::STATUS_PENDING,
                CreatorWithdrawalRequest::STATUS_UNDER_REVIEW,
                CreatorWithdrawalRequest::STATUS_APPROVED,
            ], true)) {
                return;
            }
            $this->releaseReservation($locked);
            $locked->update([
                'status' => CreatorWithdrawalRequest::STATUS_REJECTED,
                'failure_reason' => $reason,
                'admin_notes' => $reason,
            ]);
            $this->communications->notify(
                $locked->user,
                "creator-withdrawal:{$locked->id}:rejected:".sha1($reason),
                'creator_withdrawal_rejected',
                'Withdrawal request update',
                $reason,
                $locked->isPartnerWithdrawal() ? '/partner/payouts' : '/creator/finance/withdraw',
                ['message' => $reason],
                'creator_payout'
            );
        });
    }

    public function cancel(CreatorWithdrawalRequest $request): void
    {
        if (! $request->isCancellable()) {
            throw ValidationException::withMessages(['withdrawal' => ['This withdrawal cannot be cancelled.']]);
        }
        DB::transaction(function () use ($request) {
            $locked = CreatorWithdrawalRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! $locked->isCancellable()) {
                throw ValidationException::withMessages(['withdrawal' => ['This withdrawal cannot be cancelled.']]);
            }
            $this->releaseReservation($locked);
            $locked->update(['status' => CreatorWithdrawalRequest::STATUS_CANCELLED]);
        });
    }

    private function amountMinor(CreatorWithdrawalRequest $request): int
    {
        return (int) ($request->amount_minor ?? MoneyService::toMinor((string) $request->amount));
    }

    private function completeReservation(CreatorWithdrawalRequest $request): void
    {
        $feeMinor = $request->feeAmountMinor();
        if ($request->isPartnerWithdrawal()) {
            $this->partnerWallets->completeReservationWithFee($request->user, $request->grossAmountMinor(), $feeMinor, $request->reference);

            return;
        }

        $this->wallets->completeReservationWithFee($request->user, $request->grossAmountMinor(), $feeMinor, $request->reference);
    }

    private function releaseReservation(CreatorWithdrawalRequest $request): void
    {
        if ($request->isPartnerWithdrawal()) {
            $this->partnerWallets->releaseReservation($request->user, $this->amountMinor($request), $request->reference);

            return;
        }

        $this->wallets->releaseReservation($request->user, $this->amountMinor($request), $request->reference);
    }

    private function iotec(): IoTeCService
    {
        $gateway = PaymentGateway::query()->where('slug', 'iotec')->first();

        return $gateway ? new IoTeCService($gateway) : $this->iotecService;
    }

    private function enforcePeriodLimits(User $user, int $amountMinor, FinancialSetting $settings): void
    {
        $statuses = [
            CreatorWithdrawalRequest::STATUS_PENDING,
            CreatorWithdrawalRequest::STATUS_UNDER_REVIEW,
            CreatorWithdrawalRequest::STATUS_APPROVED,
            CreatorWithdrawalRequest::STATUS_PROCESSING,
            CreatorWithdrawalRequest::STATUS_PAID,
        ];
        $today = (int) CreatorWithdrawalRequest::where('user_id', $user->id)
            ->where('beneficiary_type', 'creator')
            ->whereIn('status', $statuses)
            ->whereDate('requested_at', today())
            ->sum('amount_minor');
        $month = (int) CreatorWithdrawalRequest::where('user_id', $user->id)
            ->where('beneficiary_type', 'creator')
            ->whereIn('status', $statuses)
            ->whereBetween('requested_at', [now()->startOfMonth(), now()->endOfMonth()])
            ->sum('amount_minor');

        if ($settings->daily_withdrawal_limit_minor !== null
            && $today + $amountMinor > (int) $settings->daily_withdrawal_limit_minor) {
            throw ValidationException::withMessages(['amount' => ['This request exceeds your daily withdrawal limit.']]);
        }
        if ($settings->monthly_withdrawal_limit_minor !== null
            && $month + $amountMinor > (int) $settings->monthly_withdrawal_limit_minor) {
            throw ValidationException::withMessages(['amount' => ['This request exceeds your monthly withdrawal limit.']]);
        }
    }
}
