<?php

namespace App\Http\Controllers\Api\Creator;

use App\Models\CreatorPayoutMethod;
use App\Models\CreatorWithdrawalRequest;
use App\Services\WithdrawalService;
use App\Services\IoTeCService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CreatorWithdrawalController extends CreatorBaseController
{
    public function __construct(
        private WithdrawalService $withdrawalService
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->creatorAccessAllowed($user)) {
            return $this->notCreator();
        }

        $query = CreatorWithdrawalRequest::where('user_id', $user->id)
            ->where('beneficiary_type', 'creator')
            ->with('payoutMethod')
            ->orderByDesc('requested_at');

        $perPage = min((int) $request->get('per_page', 15), 50);
        $paginator = $query->paginate($perPage);

        $items = $paginator->getCollection()->map(fn ($w) => $this->formatWithdrawal($w));

        return response()->json([
            'success' => true,
            'data' => [
                'withdrawals' => $items,
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                ],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->creatorAccessAllowed($user)) {
            return $this->notCreator();
        }

        $validated = $request->validate([
            'payout_method_id' => ['required', 'integer', 'exists:creator_payout_methods,id'],
            'amount' => ['required', 'regex:/^\\d+$/'],
        ]);

        $payoutMethod = CreatorPayoutMethod::forUser($user->id)->findOrFail($validated['payout_method_id']);

        try {
            $withdrawal = $this->withdrawalService->requestWithdrawal(
                $user,
                $payoutMethod,
                (string) $validated['amount'],
                $request->header('Idempotency-Key')
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => ['withdrawal' => $this->formatWithdrawal($withdrawal->load('payoutMethod'))],
        ], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $this->creatorAccessAllowed($user)) {
            return $this->notCreator();
        }

        $withdrawal = CreatorWithdrawalRequest::where('user_id', $user->id)
            ->where('beneficiary_type', 'creator')
            ->findOrFail($id);

        try {
            $this->withdrawalService->cancel($withdrawal);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json(['success' => true]);
    }

    private function formatWithdrawal(CreatorWithdrawalRequest $w): array
    {
        $method = $w->relationLoaded('payoutMethod') ? $w->payoutMethod : $w->payoutMethod;
        $snapshot = $w->payout_snapshot ?? [];
        $methodDisplay = ($snapshot['method_type'] ?? $method?->method_type) === 'mobile_money'
            ? (! empty($snapshot['phone_number'])
                ? IoTeCService::maskPhone((string) $snapshot['phone_number'])
                : ($method?->masked_phone ?? 'Mobile Money'))
            : ($method ? (($method->bank_name ?? 'Bank').' •••• '.substr((string) ($method->account_number ?? ''), -4)) : null);

        return [
            'id' => $w->id,
            'amount' => (float) $w->amount,
            'amount_minor' => (int) ($w->amount_minor ?? $w->amount),
            'currency' => $w->currency ?? 'UGX',
            'status' => $w->status,
            'reference' => $w->reference,
            'method_display' => $methodDisplay,
            'requested_at' => $w->requested_at?->toIso8601String(),
            'processed_at' => $w->processed_at?->toIso8601String(),
            'failure_reason' => $w->failure_reason,
            'provider_status' => $w->provider_status,
            'requested_amount_minor' => $w->grossAmountMinor(),
            'fee_rate_bps' => (int) ($w->fee_rate_bps ?? 0),
            'fee_rate_percent' => ((int) ($w->fee_rate_bps ?? 0)) / 100,
            'fee_amount_minor' => $w->feeAmountMinor(),
            'net_amount_minor' => $w->netAmountMinor(),
            'payout_number' => ($w->payout_snapshot['phone_number'] ?? null)
                ? IoTeCService::maskPhone((string) $w->payout_snapshot['phone_number'])
                : $methodDisplay,
        ];
    }
}
