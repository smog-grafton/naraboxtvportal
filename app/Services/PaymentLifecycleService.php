<?php

namespace App\Services;

use App\Models\PaymentTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Owns the translation between provider state and NaraBox's local payment state.
 * The legacy `status` column remains compatible with existing consumers; `local_status`
 * carries the additional uncertainty/staleness information.
 */
class PaymentLifecycleService
{
    public function recordProviderResponse(
        PaymentTransaction $transaction,
        array $result,
        string $source = 'reconciliation',
        bool $countReconciliation = true,
        bool $fulfillSuccess = true,
    ): PaymentTransaction {
        $updated = DB::transaction(function () use ($transaction, $result, $source, $countReconciliation): PaymentTransaction {
            $locked = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            $raw = is_array($result['raw'] ?? null) ? $result['raw'] : $result;
            $providerStatus = $this->stringValue($raw['status'] ?? $result['status'] ?? null);
            $normalized = strtolower((string) ($result['normalized'] ?? 'unknown'));
            $successValidationError = $normalized === 'success'
                ? $this->successValidationError($locked, $raw)
                : null;
            if ($successValidationError) {
                Log::warning('payment.provider_success_mismatch', [
                    'transaction_id' => $locked->id,
                    'reference' => $locked->transaction_ref,
                    'reason' => $successValidationError,
                    'provider_reference' => $this->stringValue($raw['id'] ?? null),
                    'external_reference' => $this->stringValue($raw['externalId'] ?? null),
                ]);
                $normalized = 'unknown';
                $result['normalized'] = 'unknown';
                $result['validation_error'] = $successValidationError;
            }
            $isTerminalFailure = $normalized === 'failed';
            $isSuccess = $normalized === 'success';
            $alreadySuccessful = $locked->status === 'SUCCESS';
            $isTerminal = $isSuccess || $isTerminalFailure || $alreadySuccessful;
            $localStatus = $this->localStatus($locked, $normalized);
            $legacyStatus = $locked->status;
            $failureReason = $isTerminalFailure
                ? $this->stringValue($raw['statusMessage'] ?? $result['error'] ?? null)
                : null;

            if ($isSuccess || $alreadySuccessful) {
                $legacyStatus = 'SUCCESS';
                $localStatus = 'successful';
                // A delayed/out-of-order callback must never downgrade a payment
                // that was already authoritatively confirmed.
                $failureReason = null;
            } elseif ($isTerminalFailure) {
                $legacyStatus = strtolower($providerStatus) === 'cancelled' ? 'CANCELLED' : 'FAILED';
                $localStatus = 'failed';
            } elseif ($locked->status !== 'SUCCESS') {
                // A stale/unknown attempt is still PENDING in the legacy column. This is
                // what permits old clients to understand it without treating stale as failed.
                $legacyStatus = 'PENDING';
            }

            $attempts = (int) $locked->reconciliation_attempts + ($countReconciliation ? 1 : 0);
            $values = [
                'status' => $legacyStatus,
                'local_status' => $localStatus,
                'provider_status' => $providerStatus,
                'provider_status_code' => $this->stringValue($raw['statusCode'] ?? $result['provider_status_code'] ?? null),
                'provider_status_message' => $this->stringValue($raw['statusMessage'] ?? $result['provider_status_message'] ?? null),
                'gateway_response' => array_merge($locked->gateway_response ?? [], [
                    $source => $result,
                ]),
                'raw_response' => $raw,
                'failure_reason' => $failureReason,
                'reconciliation_attempts' => $attempts,
                'last_reconciled_at' => $countReconciliation ? now() : $locked->last_reconciled_at,
                'next_reconciliation_at' => $isTerminal ? null : now()->addSeconds($this->nextDelaySeconds($attempts)),
                'completed_at' => $isTerminal ? ($locked->completed_at ?? now()) : $locked->completed_at,
            ];

            if ($source === 'callback') {
                $values['raw_callback'] = $raw;
                $values['callback_received_at'] = $locked->callback_received_at ?? now();
            }
            $providerId = $raw['id'] ?? null;
            if ($providerId !== null && $providerId !== '') {
                $values['gateway_transaction_id'] = (string) $providerId;
            }
            $externalId = $raw['externalId'] ?? null;
            if ($externalId !== null && $externalId !== '') {
                $values['external_reference'] = (string) $externalId;
            }
            if ($isSuccess) {
                $values['stale_at'] = $locked->stale_at;
            } elseif ($localStatus === 'stale') {
                $values['stale_at'] = $locked->stale_at ?? now();
            }
            $locked->update($values);

            return $locked->fresh(['paymentGateway', 'transactionable', 'subscriptionPlan', 'user']);
        });

        if ($fulfillSuccess && $updated->status === 'SUCCESS' && $updated->fulfillment_status !== 'duplicate') {
            PaymentApprovalService::grantAccess($updated);
        } elseif ($updated->status === 'FAILED') {
            try {
                event(new \App\Events\PaymentFailed($updated, $updated->failure_reason ?? 'Payment failed'));
            } catch (\Throwable $exception) {
                Log::error('payment.failure_communication_failed', [
                    'transaction_id' => $updated->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        Log::info('payment.lifecycle.updated', [
            'reference' => $updated->transaction_ref,
            'local_status' => $updated->local_status,
            'provider_status' => $updated->provider_status,
            'source' => $source,
        ]);

        return $updated->fresh(['paymentGateway']);
    }

    public function markInitiated(PaymentTransaction $transaction, array $result): PaymentTransaction
    {
        // The create response is not a substitute for a status verification. In particular,
        // never fulfill from a browser-visible redirect or an optimistic create response.
        if (($result['normalized'] ?? null) === 'success') {
            $result['normalized'] = 'pending';
        }

        return $this->recordProviderResponse($transaction, $result, 'initiation', false, false);
    }

    public function markUnknown(PaymentTransaction $transaction, ?string $message = null): PaymentTransaction
    {
        return $this->recordProviderResponse($transaction, [
            'normalized' => 'unknown',
            'error' => $message ?? 'Provider outcome is not yet known',
        ], 'reconciliation', true);
    }

    public function shouldPoll(PaymentTransaction $transaction): bool
    {
        return $transaction->status === 'PENDING'
            && (! $transaction->next_reconciliation_at || $transaction->next_reconciliation_at->lte(now()));
    }

    public function clientStatus(PaymentTransaction $transaction): array
    {
        $transaction->loadMissing('paymentGateway');
        $state = $this->effectiveLocalStatus($transaction);
        $isCard = str_contains(strtoupper((string) $transaction->provider_code), 'CARD');
        $terminal = in_array($transaction->status, ['SUCCESS', 'FAILED', 'CANCELLED'], true);
        $canRetry = $transaction->status !== 'SUCCESS'
            && ($transaction->paymentGateway?->type === 'MANUAL'
                ? false
                : in_array($state, ['failed', 'stale', 'unknown'], true));

        $message = match ($state) {
            'successful' => 'Payment confirmed. Access is ready.',
            'failed' => $transaction->failure_reason
                ?? $transaction->provider_status_message
                ?? 'The provider could not complete this payment.',
            'stale' => $isCard
                ? 'Card confirmation is taking longer than expected. You can retry checkout; we’ll continue checking this attempt automatically.'
                : 'We’re still waiting for confirmation from your network. You can try again; we’ll continue checking this attempt automatically.',
            'unknown' => $isCard
                ? 'We could not confirm the card provider response yet. We’ll continue checking this attempt automatically.'
                : 'We could not confirm the mobile-money provider response yet. You can try again; we’ll continue checking the previous attempt automatically.',
            'processing' => $isCard
                ? 'Your card payment is being processed by the payment provider.'
                : 'The mobile-money provider is processing your payment request. Check your phone if a prompt appears.',
            default => $transaction->provider_status_message
                ?? 'Waiting for the payment provider to confirm this transaction.',
        };

        return [
            'status' => $transaction->status === 'SUCCESS'
                ? 'success'
                : ($transaction->status === 'FAILED' ? 'failed' : ($transaction->status === 'CANCELLED' ? 'cancelled' : 'pending')),
            'state' => $state,
            'provider_state' => $transaction->provider_status,
            'provider_status_code' => $transaction->provider_status_code,
            'provider_status_message' => $transaction->provider_status_message,
            'terminal' => $terminal,
            'can_retry' => $canRetry,
            'message' => $message,
            'reference' => $transaction->transaction_ref,
            'redirect_url' => data_get($transaction->meta, 'return_url', '/dashboard'),
            'card_redirect_url' => data_get($transaction->meta, 'card_redirect_url'),
            'stale_at' => $transaction->stale_at?->toIso8601String(),
            'last_reconciled_at' => $transaction->last_reconciled_at?->toIso8601String(),
            'next_reconciliation_at' => $transaction->next_reconciliation_at?->toIso8601String(),
        ];
    }

    public function effectiveLocalStatus(PaymentTransaction $transaction): string
    {
        if ($transaction->status === 'SUCCESS') {
            return $transaction->fulfillment_status === 'duplicate' ? 'superseded' : 'successful';
        }
        if ($transaction->status === 'FAILED' || $transaction->status === 'CANCELLED') {
            return 'failed';
        }
        if ($transaction->local_status === 'stale' || $this->isUserStale($transaction)) {
            return 'stale';
        }

        return (string) ($transaction->local_status ?: 'waiting');
    }

    public function isUserStale(PaymentTransaction $transaction): bool
    {
        $minutes = str_contains(strtoupper((string) $transaction->provider_code), 'CARD')
            ? (int) config('payments.iotec.card_stale_minutes', 20)
            : (int) config('payments.iotec.mobile_money_stale_minutes', 5);

        return $transaction->created_at?->lte(now()->subMinutes(max(1, $minutes))) ?? false;
    }

    private function localStatus(PaymentTransaction $transaction, string $normalized): string
    {
        $status = match ($normalized) {
            'success' => 'successful',
            'failed' => 'failed',
            'processing' => 'processing',
            'unknown' => 'unknown',
            default => 'waiting',
        };

        return $status !== 'successful' && $status !== 'failed' && $this->isUserStale($transaction)
            ? 'stale'
            : $status;
    }

    private function nextDelaySeconds(int $attempts): int
    {
        $delays = array_values(array_filter(
            config('payments.iotec.reconciliation_delays_seconds', [10, 20, 40, 60, 90, 120, 180, 300, 600, 1800, 3600, 10800, 21600, 86400]),
            fn ($value): bool => is_numeric($value) && (int) $value > 0,
        ));

        if ($delays === []) {
            return 86400;
        }

        return (int) $delays[min(max(0, $attempts), count($delays) - 1)];
    }

    private function successValidationError(PaymentTransaction $transaction, array $raw): ?string
    {
        $providerId = $this->stringValue($raw['id'] ?? null);
        if ($providerId && $transaction->gateway_transaction_id
            && ! hash_equals($transaction->gateway_transaction_id, $providerId)) {
            return 'provider_reference_mismatch';
        }

        $externalId = $this->stringValue($raw['externalId'] ?? null);
        if ($externalId && ! in_array($externalId, [
            $transaction->transaction_ref,
            $transaction->external_reference,
        ], true)) {
            return 'external_reference_mismatch';
        }

        if (array_key_exists('amount', $raw)
            && (! is_numeric($raw['amount']) || abs((float) $raw['amount'] - (float) $transaction->amount) > 0.01)) {
            return 'amount_mismatch';
        }

        $currency = $this->stringValue($raw['currency'] ?? null);
        if ($currency && strtoupper($currency) !== 'UGX') {
            return 'currency_mismatch';
        }

        return null;
    }

    private function stringValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return mb_substr((string) $value, 0, 255);
    }
}
