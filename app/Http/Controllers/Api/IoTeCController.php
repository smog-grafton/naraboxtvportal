<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ReconcilePaymentTransaction;
use App\Models\CreatorWithdrawalRequest;
use App\Models\Movie;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\SubscriptionPlan;
use App\Models\TVShow;
use App\Services\FrontendUrlService;
use App\Services\IoTeCService;
use App\Services\PaymentLifecycleService;
use App\Services\WithdrawalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * @group Payments
 *
 * ioTec Pay: initiate (in-site phone prompt), status (poll by transaction_ref). Webhook for callback.
 */
class IoTeCController extends Controller
{
    public function __construct(
        private readonly FrontendUrlService $frontendUrls,
        private readonly PaymentLifecycleService $lifecycle,
    ) {}

    /**
     * Validate return_url: same-origin only (relative path or same host as frontend).
     */
    private function validateReturnUrl(?string $returnUrl): ?string
    {
        if ($returnUrl === null || $returnUrl === '') {
            return null;
        }
        $returnUrl = trim($returnUrl);
        if ($returnUrl === '') {
            return null;
        }
        if (str_starts_with($returnUrl, '/') && ! str_starts_with($returnUrl, '//')) {
            return $returnUrl;
        }
        $frontendHost = $this->frontendUrls->host();
        $parsed = parse_url($returnUrl);
        $host = $parsed['host'] ?? null;
        if ($host && strtolower($host) === strtolower($frontendHost)) {
            $path = $parsed['path'] ?? '/';
            $query = isset($parsed['query']) ? '?'.$parsed['query'] : '';

            return $path.$query;
        }

        return null;
    }

    /**
     * Initiate ioTec Pay collection (mobile money prompt, or card via hosted redirect)
     *
     * Starts a collection via ioTec Pay. Two methods are supported:
     * - `mobile_money` (default, unchanged): in-app phone prompt, no redirect.
     * - `card`: Visa/MasterCard via ioTec's PegPay-hosted form. Narabox collects only
     *   the customer's name and email; the response's `card_redirect_url` must be opened
     *   so the customer enters card details on ioTec's secure page, never in Narabox.
     *
     * Frontend should:
     * - Call this endpoint when the user chooses a payment method
     * - For `mobile_money`: poll `GET /api/v1/payments/{transaction_ref}/status`
     * - For `card`: open `card_redirect_url`, then poll the same status endpoint once the
     *   provider redirects back — a redirect alone never grants access.
     *
     * `type` and amount rules are identical to `/payments/initiate`.
     *
     * @authenticated
     *
     * @bodyParam type string required One of `RENT`, `BUY`, `SUBSCRIPTION`. Example: SUBSCRIPTION
     * @bodyParam media_id integer required_if:type,RENT,BUY The movie/TV show id for rent/buy. Example: 1
     * @bodyParam media_type string required_if:type,RENT,BUY Must be `MOVIE` or `TV_SHOW`. Example: MOVIE
     * @bodyParam subscription_plan_id integer required_if:type,SUBSCRIPTION The subscription plan id. Example: 3
     * @bodyParam method string nullable `mobile_money` (default) or `card`. Example: card
     * @bodyParam phone string required_if:method,mobile_money Uganda phone in `2567XXXXXXXX` or `07XXXXXXXX` format. Example: 256780000000
     * @bodyParam payer_name string required_if:method,card Cardholder's full name. Example: John Doe
     * @bodyParam payer_email string required_if:method,card Cardholder's email. Example: john@example.com
     * @bodyParam return_url string nullable Relative or same-origin URL to redirect to after success (eg. `/dashboard`). Example: /dashboard
     *
     * @response 200 {
     *  "transaction_ref": "NBX-IOT-ABC123XYZ0-1710240000",
     *  "payment_id": 101,
     *  "status": "PENDING",
     *  "message": "Prompt sent to 25678*****000"
     * }
     * @response 400 {
     *  "error": "ioTec Pay gateway is not available"
     * }
     * @response 401 {
     *  "error": "Unauthorized"
     * }
     * @response 422 {
     *  "error": "Invalid Uganda phone number. Use 256XXXXXXXXX or 0XXXXXXXXX."
     * }
     */
    public function initiate(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $method = $request->input('method', 'mobile_money') ?: 'mobile_money';

        $request->validate([
            'media_id' => 'required_if:type,RENT,BUY|integer',
            'media_type' => 'required_if:type,RENT,BUY|in:MOVIE,TV_SHOW',
            'type' => 'required|in:RENT,BUY,SUBSCRIPTION',
            'subscription_plan_id' => 'required_if:type,SUBSCRIPTION|exists:subscription_plans,id',
            'method' => 'nullable|in:mobile_money,card',
            'phone' => 'required_if:method,mobile_money|string|max:20',
            'payer_name' => 'required_if:method,card|string|max:150',
            'payer_email' => 'required_if:method,card|email|max:255',
            'return_url' => 'nullable|string|max:500',
        ]);

        $gateway = PaymentGateway::where('slug', 'iotec')->where('is_active', true)->first();
        if (! $gateway) {
            return response()->json(['error' => 'ioTec Pay gateway is not available'], 400);
        }

        if ($method === 'card') {
            // Admin → Payment Gateways → ioTec Pay → "Card payments enabled" is the day-to-day
            // on/off switch (no deploy needed). services.iotec.card_enabled (env) is a secondary
            // hard kill-switch that stays enforced even if the DB config is misconfigured.
            $gatewayCardEnabled = (bool) ($gateway->config['card_enabled'] ?? true);
            if (! $gatewayCardEnabled || ! config('services.iotec.card_enabled', true)) {
                return response()->json(['error' => 'Card payments are not currently available'], 400);
            }
        }

        if ($method === 'mobile_money' && ! IoTeCService::validatePhone($request->phone)) {
            return response()->json(['error' => 'Invalid Uganda phone number. Use 256XXXXXXXXX or 0XXXXXXXXX.'], 422);
        }

        $amount = 0;
        $transactionable = null;
        $subscriptionPlan = null;

        if ($request->type === 'RENT' || $request->type === 'BUY') {
            $media = $request->media_type === 'MOVIE'
                ? Movie::findOrFail($request->media_id)
                : TVShow::findOrFail($request->media_id);
            $transactionable = $media;
            $amount = $request->type === 'RENT' ? ($media->price_rent ?? 0) : ($media->price_buy ?? 0);
        } elseif ($request->type === 'SUBSCRIPTION') {
            $subscriptionPlan = SubscriptionPlan::findOrFail($request->subscription_plan_id);
            $amount = $subscriptionPlan->price;
        }

        if ($amount < 500) {
            return response()->json(['error' => 'Amount must be at least 500 UGX'], 400);
        }

        $returnUrl = $this->validateReturnUrl($request->return_url);
        $meta = $returnUrl ? ['return_url' => $returnUrl] : [];
        if ($method === 'card') {
            $meta['payer_email'] = $request->payer_email;
            $meta['payer_name'] = $request->payer_name;
        }

        $txRef = 'NBX-IOT-'.strtoupper(Str::random(10)).'-'.time();

        $retryOf = PaymentTransaction::query()
            ->where('user_id', $user->id)
            ->where('payment_gateway_id', $gateway->id)
            ->where('type', $request->type)
            ->where('status', 'PENDING')
            ->when($transactionable, fn ($query) => $query
                ->where('transactionable_type', get_class($transactionable))
                ->where('transactionable_id', $transactionable->id))
            ->when($subscriptionPlan, fn ($query) => $query->where('subscription_plan_id', $subscriptionPlan->id))
            ->where(function ($query): void {
                $query->whereIn('local_status', ['stale', 'unknown'])
                    ->orWhere(function ($query): void {
                        $query->whereNull('local_status')
                            ->where('created_at', '<=', now()->subMinutes((int) config('payments.iotec.mobile_money_stale_minutes', 5)));
                    });
            })
            ->latest('id')
            ->first();

        $transaction = PaymentTransaction::create([
            'user_id' => $user->id,
            'payment_gateway_id' => $gateway->id,
            'gateway_code' => $gateway->code,
            'type' => $request->type,
            'transactionable_type' => $transactionable ? get_class($transactionable) : null,
            'transactionable_id' => $transactionable ? $transactionable->id : null,
            'subscription_plan_id' => $subscriptionPlan?->id,
            'transaction_ref' => $txRef,
            'external_reference' => $txRef,
            'amount' => $amount,
            'status' => 'PENDING',
            'local_status' => 'initiating',
            'fulfillment_status' => 'pending',
            'retry_of_transaction_id' => $retryOf?->id,
            'raw_request' => [
                'externalId' => $txRef,
                'amount' => $amount,
                'currency' => 'UGX',
                'category' => $method === 'card' ? 'Card' : 'MobileMoney',
            ],
            'meta' => $meta,
            'provider_code' => $method === 'card' ? 'IOTEC_CARD' : 'IOTEC',
        ]);
        app(\App\Services\PartnerBenefitService::class)->applyFirstPaymentDiscount($transaction->load('user', 'transactionable'));
        $transaction->refresh();
        $amount = (float) $transaction->amount;

        $service = new IoTeCService($gateway);
        $payerNote = $request->type === 'RENT' ? 'Rent: '.($transactionable?->title ?? '') : ($request->type === 'BUY' ? 'Buy: '.($transactionable?->title ?? '') : 'Subscription: '.($subscriptionPlan?->name ?? ''));

        if ($method === 'card') {
            $cardRedirectTarget = $this->frontendUrls->url('/payment/callback', [
                'tx_ref' => $txRef,
                'provider' => 'iotec',
            ]);
            // ioTec/PegPay's hosted card form renders `payeeNote` as the "Item Description"
            // line, not `payerNote` — pass the same title + purchase-type text to both so the
            // customer sees what they're paying for instead of a generic "NaraBox".
            $result = $service->collectCard($txRef, (float) $amount, $request->payer_email, $request->payer_name, $cardRedirectTarget, $payerNote, $payerNote);
        } else {
            $result = $service->collect($txRef, (float) $amount, $request->phone, $payerNote, 'NaraBox');
        }

        if (isset($result['error'])) {
            if (($result['transport_error'] ?? false) === true) {
                $this->lifecycle->recordProviderResponse($transaction, [
                    'normalized' => 'unknown',
                    'error' => $result['error'],
                    'raw' => $result,
                ], 'initiation', false);
                ReconcilePaymentTransaction::dispatch($transaction->id)->delay(now()->addSeconds(10));

                return response()->json([
                    'transaction_ref' => $txRef,
                    'payment_id' => $transaction->id,
                    'status' => 'UNKNOWN',
                    'state' => 'unknown',
                    'can_retry' => false,
                    'message' => 'We could not confirm whether the payment request was created. We will check it automatically before another attempt.',
                ], 202);
            }

            $this->lifecycle->recordProviderResponse($transaction, [
                'normalized' => 'failed',
                'error' => $result['error'],
                'raw' => $result,
            ], 'initiation', false);

            return response()->json(['error' => $result['error']], 400);
        }

        $transaction->update([
            'gateway_transaction_id' => $result['request_id'],
            // Keep NaraBox's external reference stable. It is the idempotent recovery key
            // used when the request timed out before ioTec returned its request id.
            'external_reference' => $txRef,
            'gateway_response' => $result['raw'] ?? $result,
            'raw_response' => $result['raw'] ?? $result,
        ]);
        $transaction = $this->lifecycle->markInitiated($transaction->fresh(), $result);
        ReconcilePaymentTransaction::dispatch($transaction->id)->delay(now()->addSeconds(10));

        // Some providers can reject an initiation synchronously. Do not tell the
        // client that a prompt/card flow is pending when the provider already gave
        // us a definitive failure.
        if ($transaction->status === 'FAILED' || $transaction->status === 'CANCELLED') {
            return response()->json([
                'transaction_ref' => $txRef,
                'payment_id' => $transaction->id,
                'status' => strtolower($transaction->status),
                'state' => 'failed',
                'can_retry' => true,
                'message' => $transaction->failure_reason ?? 'The payment provider rejected this request.',
            ], 400);
        }

        if ($method === 'card') {
            if (empty($result['card_redirect_url'])) {
                return response()->json(['error' => 'ioTec did not return a card redirect URL'], 502);
            }
            $transaction->update([
                'meta' => array_merge($transaction->meta ?? [], ['card_redirect_url' => $result['card_redirect_url']]),
            ]);

            return response()->json([
                'transaction_ref' => $txRef,
                'payment_id' => $transaction->id,
                'status' => 'PENDING',
                'state' => $transaction->local_status,
                'can_retry' => false,
                'amount' => $amount,
                'original_amount' => (int) data_get($transaction->meta, 'original_amount_minor', $amount),
                'discount_amount' => (int) data_get($transaction->meta, 'discount_amount_minor', 0),
                'card_redirect_url' => $result['card_redirect_url'],
                'message' => 'Redirecting to secure card payment form',
            ]);
        }

        $masked = IoTeCService::maskPhone($request->phone);

        return response()->json([
            'transaction_ref' => $txRef,
            'payment_id' => $transaction->id,
            'status' => 'PENDING',
            'state' => $transaction->local_status,
            'can_retry' => false,
            'amount' => $amount,
            'original_amount' => (int) data_get($transaction->meta, 'original_amount_minor', $amount),
            'discount_amount' => (int) data_get($transaction->meta, 'discount_amount_minor', 0),
            'message' => 'Payment request created. If a prompt appears on '.$masked.', approve it to continue.',
        ]);
    }

    /**
     * Poll ioTec Pay payment status
     *
     * Polls the current status of an ioTec payment created via `POST /iotec/initiate`.
     * New clients should use the normalized `GET /payments/{transaction_ref}/status`
     * endpoint; this legacy endpoint remains compatible with existing clients.
     *
     * Normalized statuses:
     * - `success`   → payment completed, access granted, `redirect_url` provided
     * - `failed`    → permanently failed (insufficient funds, timeout, etc.)
     * - `pending`   → still waiting for user/network confirmation
     *
     * @authenticated
     *
     * @bodyParam transaction_ref string The `transaction_ref` from `/iotec/initiate`. Example: NBX-IOT-ABC123XYZ0-1710240000
     * @bodyParam payment_id integer The internal `payment_transactions.id` (alternative to transaction_ref). Example: 101
     *
     * @response 200 scenario="Success" {
     *  "status": "success",
     *  "redirect_url": "/dashboard"
     * }
     * @response 200 scenario="Failed" {
     *  "status": "failed",
     *  "redirect_url": "/dashboard",
     *  "message": "Payment failed"
     * }
     * @response 200 scenario="Pending" {
     *  "status": "pending",
     *  "message": "Waiting for confirmation"
     * }
     * @response 401 {
     *  "error": "Unauthorized"
     * }
     * @response 404 {
     *  "error": "Transaction not found"
     * }
     */
    public function status(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $request->validate([
            'transaction_ref' => 'nullable|string',
            'payment_id' => 'nullable|integer',
        ]);

        if (! $request->transaction_ref && ! $request->payment_id) {
            return response()->json(['error' => 'Provide transaction_ref or payment_id'], 422);
        }

        $query = PaymentTransaction::where('user_id', $user->id)->where('payment_gateway_id', PaymentGateway::where('slug', 'iotec')->value('id'));
        if ($request->transaction_ref) {
            $query->where('transaction_ref', $request->transaction_ref);
        } else {
            $query->where('id', $request->payment_id);
        }
        $transaction = $query->first();
        if (! $transaction) {
            return response()->json(['error' => 'Transaction not found'], 404);
        }

        if ($this->lifecycle->shouldPoll($transaction)) {
            // Keep the customer-facing status path self-healing when a deployment's
            // queue worker is delayed or temporarily unavailable. The job lock and
            // its due-time guard prevent concurrent browser polls from hammering ioTec;
            // the job schedules the next progressive background check when still pending.
            ReconcilePaymentTransaction::dispatchSync($transaction->id);
            $transaction->refresh();
        }

        $payload = $this->lifecycle->clientStatus($transaction);
        $payload['redirect_url'] = $this->getRedirectUrl($transaction);

        return response()->json($payload);
    }

    /**
     * Lightweight endpoint health check. ioTec callbacks must use POST; this GET
     * response prevents an operator/browser check from being rendered as a framework
     * 405 error without weakening webhook authentication or processing.
     */
    public function webhookInfo()
    {
        return response()->json([
            'status' => 'ok',
            'webhook' => 'iotec',
            'accepted_method' => 'POST',
            'message' => 'Webhook endpoint is active. Send authenticated provider callbacks with POST.',
        ]);
    }

    /**
     * ioTec webhook callback
     *
     * Called server-to-server by ioTec when a transaction changes status.
     * This endpoint:
     * - Locates the corresponding `payment_transactions` row
     * - Persists the callback and provider state
     * - Queues authoritative provider verification before success fulfillment
     * - Handles definitive provider failures without touching payout records
     *
     * You normally do **not** call this from the frontend.
     */
    public function webhook(Request $request)
    {
        if (! $this->hasValidWebhookToken($request)) {
            return response()->json(['error' => 'Invalid webhook credentials'], 401);
        }

        $payload = $this->decodeWebhookPayload($request);
        if ($payload === null) {
            return response()->json(['error' => 'Invalid JSON payload'], 400);
        }
        $requestId = $this->callbackString($payload['id'] ?? null);
        $externalId = $this->callbackString($payload['externalId'] ?? null);
        $status = $this->callbackString($payload['status'] ?? null);

        if ((! $requestId && ! $externalId) || ! $status) {
            return response()->json(['error' => 'Invalid payload'], 400);
        }

        [$transaction, $matchingError] = $this->findCollectionTransaction($requestId, $externalId);
        if ($matchingError) {
            Log::warning('iotec.collection_callback.identifier_mismatch', [
                'provider_reference' => $requestId,
                'external_reference' => $externalId,
                'payload_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            ]);

            return response()->json(['error' => 'Callback identifiers do not match'], 409);
        }
        if (! $transaction) {
            Log::warning('iotec.collection_callback.unmatched', [
                'provider_reference' => $requestId,
                'external_reference' => $externalId,
                'provider_status' => $status,
                'payload_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            ]);

            // The payload was authenticated and accepted. A 202 avoids an endless
            // provider retry loop while preserving enough identifiers for investigation.
            return response()->json(['status' => 'accepted', 'matched' => false], 202);
        }

        $normalized = match (strtolower((string) $status)) {
            // This endpoint has already authenticated the provider and matched
            // its references. The lifecycle validates amount/currency and grants
            // access idempotently without depending on a queue worker.
            'success' => 'success',
            'failed', 'cancelled', 'rejected', 'rolledback' => 'failed',
            'senttovendor' => 'processing',
            'pending', 'awaitingapproval', 'scheduled' => 'pending',
            default => 'unknown',
        };
        $updated = $this->lifecycle->recordProviderResponse($transaction, [
            'normalized' => $normalized,
            'status' => $status,
            'raw' => $payload,
        ], 'callback', false, true);
        if ($updated->status === 'PENDING') {
            ReconcilePaymentTransaction::dispatch($updated->id);
        }

        return response()->json(['status' => 'accepted', 'matched' => true]);
    }

    public function disbursementWebhookInfo()
    {
        return response()->json([
            'status' => 'ok',
            'webhook' => 'iotec-disbursement',
            'accepted_method' => 'POST',
            'message' => 'Disbursement webhook is active. Send authenticated provider callbacks with POST.',
        ]);
    }

    /**
     * ioTec outgoing-payment callback. This route is intentionally separate from
     * Collection so payout events can never invoke customer entitlement logic.
     */
    public function disbursementWebhook(Request $request, WithdrawalService $withdrawals)
    {
        if (! $this->hasValidWebhookToken($request)) {
            return response()->json(['error' => 'Invalid webhook credentials'], 401);
        }

        $payload = $this->decodeWebhookPayload($request);
        if ($payload === null) {
            return response()->json(['error' => 'Invalid JSON payload'], 400);
        }
        $requestId = $this->callbackString($payload['id'] ?? null);
        $externalId = $this->callbackString($payload['externalId'] ?? null);
        $status = $this->callbackString($payload['status'] ?? null);
        if ((! $requestId && ! $externalId) || ! $status) {
            return response()->json(['error' => 'Invalid payload'], 400);
        }

        $byProvider = $requestId
            ? CreatorWithdrawalRequest::where('gateway_reference', $requestId)->first()
            : null;
        $byExternal = $externalId
            ? CreatorWithdrawalRequest::where(function ($query) use ($externalId): void {
                $query->where('external_id', $externalId)
                    ->orWhere('reference', $externalId);
            })->first()
            : null;
        if ($byProvider && $byExternal && $byProvider->id !== $byExternal->id) {
            Log::warning('iotec.disbursement_callback.identifier_mismatch', [
                'provider_reference' => $requestId,
                'external_reference' => $externalId,
                'payload_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            ]);

            return response()->json(['error' => 'Callback identifiers do not match'], 409);
        }

        $withdrawal = $byProvider ?: $byExternal;
        if (! $withdrawal) {
            Log::warning('iotec.disbursement_callback.unmatched', [
                'provider_reference' => $requestId,
                'external_reference' => $externalId,
                'provider_status' => $status,
                'payload_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            ]);

            return response()->json(['status' => 'accepted', 'matched' => false], 202);
        }
        if ($withdrawal->gateway_used !== 'iotec'
            || ($requestId && $withdrawal->gateway_reference && ! hash_equals($withdrawal->gateway_reference, $requestId))
            || ($externalId && ! in_array($externalId, array_filter([$withdrawal->external_id, $withdrawal->reference]), true))) {
            return response()->json(['error' => 'Callback identifiers do not match'], 409);
        }

        if (! $withdrawal->gateway_reference && $requestId) {
            $withdrawal->update(['gateway_reference' => $requestId]);
        }
        $providerReference = (string) ($withdrawal->gateway_reference ?: $requestId);
        $withdrawal->payoutAttempts()->create([
            'gateway' => 'iotec',
            'gateway_request' => ['callback_for' => $providerReference],
            'gateway_response' => $payload,
            'status' => 'callback',
            'external_id' => $requestId,
            'attempted_at' => now(),
            'notes' => 'Authenticated ioTec disbursement callback.',
        ]);
        $updated = $withdrawals->applyProviderStatus($providerReference, $status, $payload);

        return response()->json(['status' => 'accepted', 'matched' => $updated !== null]);
    }

    private function hasValidWebhookToken(Request $request): bool
    {
        $configuredToken = (string) config('services.iotec.webhook_token', '');
        $providedToken = $request->header('X-NaraBox-IOTec-Token');

        return $configuredToken !== ''
            && is_string($providedToken)
            && $providedToken !== ''
            && hash_equals($configuredToken, $providedToken);
    }

    private function decodeWebhookPayload(Request $request): ?array
    {
        try {
            $payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($payload) ? $payload : null;
    }

    private function callbackString(mixed $value): ?string
    {
        return is_string($value) || is_int($value)
            ? (($value = trim((string) $value)) !== '' ? mb_substr($value, 0, 255) : null)
            : null;
    }

    /** @return array{0: ?PaymentTransaction, 1: ?string} */
    private function findCollectionTransaction(?string $requestId, ?string $externalId): array
    {
        $byProvider = $requestId
            ? PaymentTransaction::with('paymentGateway')->where('gateway_transaction_id', $requestId)->first()
            : null;
        $byExternal = $externalId
            ? PaymentTransaction::with('paymentGateway')->where(function ($query) use ($externalId): void {
                $query->where('transaction_ref', $externalId)
                    ->orWhere('external_reference', $externalId);
            })->first()
            : null;

        if ($byProvider && $byExternal && $byProvider->id !== $byExternal->id) {
            return [null, 'identifier_mismatch'];
        }
        $transaction = $byProvider ?: $byExternal;
        if (! $transaction) {
            return [null, null];
        }
        if (strtolower((string) $transaction->paymentGateway?->slug) !== 'iotec'
            || ($requestId && $transaction->gateway_transaction_id && ! hash_equals($transaction->gateway_transaction_id, $requestId))
            || ($externalId && ! in_array($externalId, [$transaction->transaction_ref, $transaction->external_reference], true))) {
            return [null, 'identifier_mismatch'];
        }

        return [$transaction, null];
    }

    private function getRedirectUrl(PaymentTransaction $transaction): string
    {
        $meta = $transaction->meta ?? [];
        $returnUrl = $meta['return_url'] ?? null;
        if ($returnUrl && str_starts_with($returnUrl, '/') && ! str_starts_with($returnUrl, '//')) {
            return $returnUrl;
        }

        return '/dashboard';
    }
}
