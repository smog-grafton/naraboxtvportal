<?php

namespace App\Services;

use App\Models\PaymentGateway;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class IoTeCService
{
    private string $clientId;

    private string $clientSecret;

    private string $grantType;

    private string $idBaseUrl;

    private string $payBaseUrl;

    private ?string $walletId = null;

    private string $tokenCacheKey;

    public function __construct(?PaymentGateway $gateway = null)
    {
        if ($gateway && $gateway->slug === 'iotec') {
            $config = $gateway->config;
            $this->clientId = (string) ($config['client_id'] ?? env('IOTEC_CLIENT_ID', ''));
            $this->clientSecret = (string) ($config['client_secret'] ?? env('IOTEC_CLIENT_SECRET', ''));
            $this->grantType = (string) ($config['grant_type'] ?? env('IOTEC_GRANT_TYPE', 'client_credentials'));
            $this->idBaseUrl = rtrim((string) ($config['id_base_url'] ?? env('IOTEC_ID_BASE_URL', 'https://id.iotec.io')), '/');
            $this->payBaseUrl = rtrim((string) ($config['pay_base_url'] ?? env('IOTEC_PAY_BASE_URL', 'https://pay.iotec.io')), '/');
            $walletId = $config['wallet_id'] ?? env('IOTEC_WALLET_ID', '');
            $this->walletId = $walletId !== '' ? trim((string) $walletId) : null;
        } else {
            $this->clientId = (string) env('IOTEC_CLIENT_ID', '');
            $this->clientSecret = (string) env('IOTEC_CLIENT_SECRET', '');
            $this->grantType = (string) env('IOTEC_GRANT_TYPE', 'client_credentials');
            $this->idBaseUrl = rtrim((string) env('IOTEC_ID_BASE_URL', 'https://id.iotec.io'), '/');
            $this->payBaseUrl = rtrim((string) env('IOTEC_PAY_BASE_URL', 'https://pay.iotec.io'), '/');
            $walletId = env('IOTEC_WALLET_ID', '');
            $this->walletId = $walletId !== '' ? trim($walletId) : null;
        }

        // Gateways can be configured per database record. A single global token cache
        // could otherwise reuse one wallet's token for another wallet.
        $this->tokenCacheKey = 'iotec_access_token:'.sha1($this->clientId.'|'.$this->idBaseUrl);
    }

    /**
     * Normalize Uganda phone to 256XXXXXXXXX. Accepts +256, 256, 0XXXXXXXXX.
     */
    public static function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone);
        if (str_starts_with($digits, '256')) {
            return $digits;
        }
        if (str_starts_with($digits, '0')) {
            return '256'.substr($digits, 1);
        }

        return '256'.$digits;
    }

    /**
     * Validate Uganda MSISDN (9 digits after 256, so 12 total).
     */
    public static function validatePhone(string $phone): bool
    {
        $normalized = self::normalizePhone($phone);

        return strlen($normalized) === 12 && str_starts_with($normalized, '256') && ctype_digit($normalized);
    }

    /**
     * Mask phone for logs: +256***456
     */
    public static function maskPhone(string $phone): string
    {
        $n = self::normalizePhone($phone);
        if (strlen($n) < 4) {
            return '***';
        }

        return '+'.substr($n, 0, 3).'***'.substr($n, -3);
    }

    /**
     * Get OAuth2 access token (cached until expiry - 30s buffer).
     */
    public function getAccessToken(): ?string
    {
        $cached = Cache::get($this->tokenCacheKey);
        if ($cached) {
            return $cached;
        }

        try {
            $response = Http::asForm()
                ->connectTimeout((int) config('services.iotec.connect_timeout', 10))
                ->timeout((int) config('services.iotec.timeout', 30))
                ->post($this->idBaseUrl.'/connect/token', [
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'grant_type' => $this->grantType,
                ]);
        } catch (Throwable $exception) {
            Log::warning('ioTec token transport failure', [
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        $data = $response->json();
        if (! $response->successful() || empty($data['access_token'])) {
            Log::warning('ioTec token request failed', [
                'status' => $response->status(),
            ]);

            return null;
        }

        $ttl = max(60, (int) ($data['expires_in'] ?? 300) - 30);
        Cache::put($this->tokenCacheKey, $data['access_token'], $ttl);

        return $data['access_token'];
    }

    public function isConfigured(): bool
    {
        return $this->clientId !== '' && $this->clientSecret !== '' && $this->walletId !== null && $this->walletId !== '';
    }

    /**
     * Initiate collection (mobile money prompt). Amount in UGX, min 500.
     * Returns ['request_id' => uuid, 'status' => string] or ['error' => message].
     */
    public function collect(string $transactionRef, float $amount, string $payer, ?string $payerNote = null, ?string $payeeNote = null): array
    {
        $token = $this->getAccessToken();
        if (! $token) {
            return ['error' => 'Failed to obtain ioTec access token'];
        }

        $amountInt = (int) round($amount);
        if ($amountInt < 500) {
            return ['error' => 'Amount must be at least 500 UGX'];
        }

        $payerNormalized = self::normalizePhone($payer);
        if (! self::validatePhone($payer)) {
            return ['error' => 'Invalid Uganda phone number'];
        }

        if ($this->walletId === null || $this->walletId === '') {
            return ['error' => 'ioTec Wallet ID is not configured. Please set it in Admin → Payment Gateways → ioTec Pay.'];
        }

        $payload = [
            'amount' => $amountInt,
            'payer' => $payerNormalized,
            'externalId' => $transactionRef,
            'currency' => 'UGX',
        ];
        if ($this->walletId !== null && $this->walletId !== '') {
            $payload['walletId'] = $this->walletId;
        }
        if ($payerNote !== null && $payerNote !== '') {
            $payload['payerNote'] = substr($payerNote, 0, 100);
        }
        if ($payeeNote !== null && $payeeNote !== '') {
            $payload['payeeNote'] = substr($payeeNote, 0, 100);
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->connectTimeout((int) config('services.iotec.connect_timeout', 10))
                ->timeout((int) config('services.iotec.timeout', 30))
                ->post($this->payBaseUrl.'/api/collections/collect', $payload);
        } catch (Throwable $exception) {
            Log::warning('ioTec collect transport failure', [
                'external_id' => $transactionRef,
                'error' => $exception->getMessage(),
            ]);

            return [
                'error' => 'ioTec did not confirm whether the payment request was created.',
                'transport_error' => true,
            ];
        }

        $data = $response->json();
        if (! $response->successful()) {
            Log::warning('ioTec collect failed', [
                'status' => $response->status(),
                'external_id' => $transactionRef,
                'payer_masked' => self::maskPhone($payer),
            ]);

            return [
                'error' => $data['error'] ?? $data['message'] ?? $response->body() ?: 'Collect request failed',
            ];
        }

        $requestId = $data['id'] ?? null;
        $status = $data['status'] ?? 'Pending';
        if (! $requestId) {
            return ['error' => 'No request id in ioTec response'];
        }

        return [
            'request_id' => $requestId,
            'status' => $status,
            'normalized' => $this->mapStatus($status),
            'provider_status_code' => $data['statusCode'] ?? null,
            'provider_status_message' => $data['statusMessage'] ?? null,
            'raw' => $data,
        ];
    }

    /**
     * Initiate a card (Visa/MasterCard) collection via ioTec's PegPay-hosted redirect flow.
     * Amount in UGX, min 500. Customer completes entry on ioTec's hosted form; Narabox never
     * touches card details. Returns ['request_id', 'status', 'card_redirect_url', 'raw'] or ['error'].
     */
    public function collectCard(
        string $transactionRef,
        float $amount,
        string $payerEmail,
        ?string $payerName,
        string $redirectUrl,
        ?string $payerNote = null,
        ?string $payeeNote = null
    ): array {
        $token = $this->getAccessToken();
        if (! $token) {
            return ['error' => 'Failed to obtain ioTec access token'];
        }

        $amountInt = (int) round($amount);
        if ($amountInt < 500) {
            return ['error' => 'Amount must be at least 500 UGX'];
        }

        if (! filter_var($payerEmail, FILTER_VALIDATE_EMAIL)) {
            return ['error' => 'Invalid email address'];
        }

        if ($this->walletId === null || $this->walletId === '') {
            return ['error' => 'ioTec Wallet ID is not configured. Please set it in Admin → Payment Gateways → ioTec Pay.'];
        }

        // The public PaymentCategory enum in ioTec's OpenAPI doc (MobileMoney|WalletToWallet|
        // BankTransfer) does not list "Card" - that's a stale/incomplete doc, not the real
        // contract. Confirmed empirically against the live API (2026-07-16): omitting `category`
        // makes ioTec default to MSISDN validation, rejecting an email payer with "Invalid Payer
        // <email>". Sending `category: "Card"` (exact case) is required and returns a working
        // `cardRedirectUrl` + `vendor: Visa/MasterCard`.
        $payload = [
            'amount' => $amountInt,
            'payer' => $payerEmail,
            'payerName' => $payerName !== null && $payerName !== '' ? substr($payerName, 0, 150) : null,
            'externalId' => $transactionRef,
            'currency' => 'UGX',
            'walletId' => $this->walletId,
            'redirectUrl' => $redirectUrl,
            'category' => 'Card',
        ];
        if ($payerNote !== null && $payerNote !== '') {
            $payload['payerNote'] = substr($payerNote, 0, 100);
        }
        if ($payeeNote !== null && $payeeNote !== '') {
            $payload['payeeNote'] = substr($payeeNote, 0, 100);
        }
        $payload = array_filter($payload, fn ($v) => $v !== null);

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->connectTimeout((int) config('services.iotec.connect_timeout', 10))
                ->timeout((int) config('services.iotec.timeout', 30))
                ->post($this->payBaseUrl.'/api/collections/collect', $payload);
        } catch (Throwable $exception) {
            Log::warning('ioTec card collect transport failure', [
                'external_id' => $transactionRef,
                'error' => $exception->getMessage(),
            ]);

            return [
                'error' => 'ioTec did not confirm whether the card payment request was created.',
                'transport_error' => true,
            ];
        }

        $data = $response->json();
        if (! $response->successful()) {
            Log::warning('ioTec card collect failed', [
                'status' => $response->status(),
                'external_id' => $transactionRef,
            ]);

            return [
                'error' => $data['error'] ?? $data['message'] ?? $response->body() ?: 'Card collect request failed',
            ];
        }

        $requestId = $data['id'] ?? null;
        if (! $requestId) {
            return ['error' => 'No request id in ioTec response'];
        }

        return [
            'request_id' => $requestId,
            'status' => $data['status'] ?? 'Pending',
            'normalized' => $this->mapStatus((string) ($data['status'] ?? 'Pending')),
            'provider_status_code' => $data['statusCode'] ?? null,
            'provider_status_message' => $data['statusMessage'] ?? null,
            'card_redirect_url' => $data['cardRedirectUrl'] ?? null,
            'vendor' => $data['vendor'] ?? null,
            'raw' => $data,
        ];
    }

    /**
     * Get collection status. Returns normalized: pending | success | failed | cancelled | timeout.
     */
    public function getStatus(string $requestId): array
    {
        return $this->fetchStatus('/api/collections/status/'.rawurlencode($requestId));
    }

    /**
     * Recover a collection after an initiation timeout using NaraBox's external reference.
     * A not-found/transport response is deliberately `unknown`, never `failed`.
     */
    public function getStatusByExternalId(string $externalId): array
    {
        return $this->fetchStatus('/api/collections/external-id/'.rawurlencode($externalId));
    }

    private function fetchStatus(string $path): array
    {
        $token = $this->getAccessToken();
        if (! $token) {
            return ['normalized' => 'unknown', 'error' => 'ioTec status could not be authenticated', 'transport_error' => true];
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->connectTimeout((int) config('services.iotec.connect_timeout', 10))
                ->timeout((int) config('services.iotec.timeout', 30))
                ->get($this->payBaseUrl.$path);
        } catch (Throwable $exception) {
            Log::warning('ioTec status transport failure', ['path' => $path, 'error' => $exception->getMessage()]);

            return ['normalized' => 'unknown', 'error' => 'ioTec status is temporarily unavailable', 'transport_error' => true];
        }

        $data = is_array($response->json()) ? $response->json() : [];
        if (! $response->successful()) {
            return [
                'normalized' => 'unknown',
                'error' => $data['message'] ?? $data['statusMessage'] ?? 'ioTec status could not be confirmed',
                'transport_error' => true,
                'http_status' => $response->status(),
                'raw' => $data,
            ];
        }

        $status = (string) ($data['status'] ?? 'Pending');

        return [
            'normalized' => $this->mapStatus($status),
            'status' => $status,
            'provider_status_code' => $data['statusCode'] ?? null,
            'provider_status_message' => $data['statusMessage'] ?? null,
            'raw' => $data,
        ];
    }

    private function mapStatus(string $status): string
    {
        $s = strtolower($status);
        if ($s === 'success') {
            return 'success';
        }
        if (in_array($s, ['failed', 'cancelled', 'rejected', 'rolledback'], true)) {
            return 'failed';
        }
        if ($s === 'senttovendor') {
            return 'processing';
        }
        if (in_array($s, ['pending', 'awaitingapproval', 'scheduled'], true)) {
            return 'pending';
        }

        return 'unknown';
    }

    /**
     * Initiate disbursement (mobile money payout). Amount in UGX, min 500.
     * Returns ['request_id' => uuid, 'status' => string, 'raw' => array] or ['error' => message].
     */
    public function disburse(
        string $externalId,
        int $amount,
        string $payeeMsisdn,
        ?string $payeeName = null,
        ?string $payeeNote = null,
        ?string $payerNote = null
    ): array {
        $token = $this->getAccessToken();
        if (! $token) {
            return ['error' => 'Failed to obtain ioTec access token'];
        }

        $amountInt = $amount;
        if ($amountInt < 500) {
            return ['error' => 'Amount must be at least 500 UGX'];
        }

        $payeeNormalized = self::normalizePhone($payeeMsisdn);
        if (! self::validatePhone($payeeMsisdn)) {
            return ['error' => 'Invalid Uganda phone number'];
        }

        if ($this->walletId === null || $this->walletId === '') {
            return ['error' => 'ioTec Wallet ID is not configured.'];
        }

        $payload = [
            'amount' => $amountInt,
            'payee' => $payeeNormalized,
            'externalId' => $externalId,
            'currency' => 'UGX',
            'walletId' => $this->walletId,
            'category' => 'MobileMoney',
        ];
        if ($payeeName !== null && $payeeName !== '') {
            $payload['payeeName'] = substr($payeeName, 0, 200);
        }
        if ($payeeNote !== null && $payeeNote !== '') {
            $payload['payeeNote'] = substr($payeeNote, 0, 100);
        }
        if ($payerNote !== null && $payerNote !== '') {
            $payload['payerNote'] = substr($payerNote, 0, 100);
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->connectTimeout((int) config('services.iotec.connect_timeout', 10))
                ->timeout((int) config('services.iotec.timeout', 30))
                ->post($this->payBaseUrl.'/api/disbursements/disburse', $payload);
        } catch (Throwable $exception) {
            Log::warning('ioTec disburse transport failure', [
                'external_id' => $externalId,
                'payee_masked' => self::maskPhone($payeeMsisdn),
                'error' => $exception->getMessage(),
            ]);

            return [
                'error' => 'ioTec did not confirm whether the payout request was created.',
                'transport_error' => true,
            ];
        }

        $data = $response->json();
        if (! $response->successful()) {
            Log::warning('ioTec disburse failed', [
                'status' => $response->status(),
                'external_id' => $externalId,
                'payee_masked' => self::maskPhone($payeeMsisdn),
            ]);

            return [
                'error' => $data['message'] ?? $data['error'] ?? $response->body() ?: 'Disburse request failed',
            ];
        }

        $requestId = $data['id'] ?? null;
        $status = $data['status'] ?? 'Pending';
        if (! $requestId) {
            return ['error' => 'No request id in ioTec response'];
        }

        return [
            'request_id' => $requestId,
            'status' => $status,
            'normalized' => $this->mapStatus($status),
            'raw' => $data,
        ];
    }

    /**
     * Get disbursement status. Returns ['normalized' => ..., 'status' => ..., 'raw' => ...] or ['error' => ...].
     */
    public function getDisbursementStatus(string $transactionId): array
    {
        return $this->fetchDisbursementStatus('/api/disbursements/status/'.rawurlencode($transactionId));
    }

    public function getDisbursementStatusByExternalId(string $externalId): array
    {
        return $this->fetchDisbursementStatus('/api/disbursements/external-id/'.rawurlencode($externalId));
    }

    private function fetchDisbursementStatus(string $path): array
    {
        $token = $this->getAccessToken();
        if (! $token) {
            return ['normalized' => 'unknown', 'error' => 'ioTec status could not be authenticated', 'transport_error' => true];
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->connectTimeout((int) config('services.iotec.connect_timeout', 10))
                ->timeout((int) config('services.iotec.timeout', 30))
                ->get($this->payBaseUrl.$path);
        } catch (Throwable $exception) {
            Log::warning('ioTec disbursement status transport failure', ['path' => $path, 'error' => $exception->getMessage()]);

            return ['normalized' => 'unknown', 'error' => 'ioTec status is temporarily unavailable', 'transport_error' => true];
        }

        $data = is_array($response->json()) ? $response->json() : [];
        if (! $response->successful()) {
            return [
                'normalized' => 'unknown',
                'error' => $data['message'] ?? $data['statusMessage'] ?? 'ioTec status could not be confirmed',
                'transport_error' => $response->serverError() || $response->status() === 429,
                'http_status' => $response->status(),
                'raw' => $data,
            ];
        }

        $status = (string) ($data['status'] ?? 'Pending');

        return [
            'normalized' => $this->mapStatus($status),
            'status' => $status,
            'provider_status_code' => $data['statusCode'] ?? null,
            'provider_status_message' => $data['statusMessage'] ?? null,
            'raw' => $data,
        ];
    }

    /**
     * Initiate bank account disbursement.
     * Returns ['request_id' => uuid, 'status' => string, 'raw' => array] or ['error' => message].
     */
    public function bankDisburse(
        string $externalId,
        float $amount,
        string $accountName,
        string $accountNumber,
        ?string $bankId = null,
        ?string $bankIdentificationCode = null
    ): array {
        $token = $this->getAccessToken();
        if (! $token) {
            return ['error' => 'Failed to obtain ioTec access token'];
        }

        $amountInt = (int) round($amount);
        if ($amountInt < 500) {
            return ['error' => 'Amount must be at least 500 UGX'];
        }

        if ($this->walletId === null || $this->walletId === '') {
            return ['error' => 'ioTec Wallet ID is not configured.'];
        }

        $payload = [
            'amount' => $amountInt,
            'accountName' => $accountName,
            'accountNumber' => $accountNumber,
            'walletId' => $this->walletId,
            'externalId' => $externalId,
            'currency' => 'UGX',
        ];
        if ($bankId) {
            $payload['bankId'] = $bankId;
        }
        if ($bankIdentificationCode) {
            $payload['bankIdentificationCode'] = $bankIdentificationCode;
        }

        $response = Http::withToken($token)
            ->acceptJson()
            ->post($this->payBaseUrl.'/api/disbursements/bank-disburse', $payload);

        $data = $response->json();
        if (! $response->successful()) {
            Log::warning('ioTec bank disburse failed', [
                'status' => $response->status(),
                'external_id' => $externalId,
            ]);

            return [
                'error' => $data['message'] ?? $data['error'] ?? $response->body() ?: 'Bank disburse request failed',
            ];
        }

        $requestId = $data['id'] ?? null;
        $status = $data['status'] ?? 'Pending';
        if (! $requestId) {
            return ['error' => 'No request id in ioTec response'];
        }

        return [
            'request_id' => $requestId,
            'status' => $status,
            'raw' => $data,
        ];
    }
}
