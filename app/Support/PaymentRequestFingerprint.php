<?php

namespace App\Support;

use App\Models\PaymentTransaction;
use Illuminate\Http\Request;

/** Stable, non-sensitive comparison for idempotent payment initiation. */
class PaymentRequestFingerprint
{
    public static function fromRequest(Request $request, ?string $gateway = null): string
    {
        return hash('sha256', json_encode([
            'type' => strtoupper((string) $request->input('type')),
            'gateway' => strtolower((string) ($gateway ?? $request->input('gateway_id') ?? 'generic')),
            'gateway_id' => (int) $request->input('gateway_id'),
            'plan_id' => (int) $request->input('subscription_plan_id'),
            'media_type' => strtoupper(str_replace('-', '_', (string) $request->input('media_type'))),
            'media_id' => (int) $request->input('media_id'),
            'currency' => strtoupper((string) $request->input('currency', 'UGX')),
        ], JSON_THROW_ON_ERROR));
    }

    public static function fromTransaction(PaymentTransaction $transaction): string
    {
        if ($fingerprint = data_get($transaction->meta, 'idempotency_fingerprint')) {
            return (string) $fingerprint;
        }
        $mediaType = match ($transaction->transactionable_type) {
            'App\\Models\\TVShow' => 'TV_SHOW',
            'App\\Models\\Movie' => 'MOVIE',
            default => '',
        };
        return hash('sha256', json_encode([
            'type' => strtoupper((string) $transaction->type),
            'gateway' => strtolower((string) ($transaction->paymentGateway?->slug ?: $transaction->gateway_code ?: 'generic')),
            'gateway_id' => (int) $transaction->payment_gateway_id,
            'plan_id' => (int) $transaction->subscription_plan_id,
            'media_type' => $mediaType,
            'media_id' => (int) $transaction->transactionable_id,
            'currency' => strtoupper((string) data_get($transaction->raw_request, 'currency', data_get($transaction->meta, 'currency', 'UGX'))),
        ], JSON_THROW_ON_ERROR));
    }
}
