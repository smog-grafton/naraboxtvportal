<?php

namespace App\Services;

use App\Models\Partner;
use App\Models\PartnerAttribution;
use App\Models\PartnerEarning;
use App\Models\PaymentTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PartnerTransactionAssignmentService
{
    public function __construct(
        private readonly RevenueAllocationService $allocations,
        private readonly CreatorAuditService $audit,
        private readonly PartnerCommissionPolicy $policy
    ) {}

    public function assignUnattributed(
        PaymentTransaction $transaction,
        Partner $partner,
        User $admin,
        string $reason
    ): PartnerEarning {
        if (! $partner->isActiveAt()) {
            throw ValidationException::withMessages([
                'partner_id' => ['Payments can only be assigned to an active partner.'],
            ]);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => ['An admin reason is required.']]);
        }
        if ($transaction->status !== 'SUCCESS') {
            throw ValidationException::withMessages([
                'transaction_id' => ['Only a successful transaction can be assigned.'],
            ]);
        }

        return DB::transaction(function () use ($transaction, $partner, $admin, $reason): PartnerEarning {
            $transaction = PaymentTransaction::query()->with('user')->lockForUpdate()->findOrFail($transaction->id);
            $existingEarning = PartnerEarning::query()
                ->where('transaction_id', $transaction->id)
                ->whereNotIn('status', ['reversed'])
                ->lockForUpdate()
                ->first();
            if ($existingEarning) {
                if ($existingEarning->partner_id === $partner->id) {
                    return $existingEarning;
                }
                $this->assertReassignmentCanBeReversed($existingEarning);
            }

            $attribution = PartnerAttribution::query()->where('user_id', $transaction->user_id)->lockForUpdate()->first();
            if (! $this->policy->paysFor($partner, $transaction)) {
                throw ValidationException::withMessages([
                    'transaction_id' => ['This viewer had already paid before this payment, and '.$partner->display_name.' earns on first payments only. No money was posted.'],
                ]);
            }

            $oldPartnerId = $existingEarning?->partner_id ?? $attribution?->partner_id;
            $oldPartner = $existingEarning?->partner ?? $attribution?->partner;
            $oldAmount = (int) ($existingEarning?->partner_amount_minor ?? 0);

            if ($existingEarning && $existingEarning->partner_id !== $partner->id) {
                app(PartnerWalletService::class)->reverse(
                    $existingEarning->user,
                    $existingEarning,
                    max(1, (int) $existingEarning->gross_amount_minor),
                    'admin-reassignment:'.$transaction->id.':partner:'.$partner->id
                );
            }

            if (! $attribution) {
                $validFrom = $transaction->created_at ?? now();
                $attribution = PartnerAttribution::query()->create([
                    'user_id' => $transaction->user_id,
                    'partner_id' => $partner->id,
                    'attribution_method' => 'manual_admin',
                    'referral_code' => $partner->referral_code,
                    'attributed_at' => now(),
                    'commission_valid_from' => $validFrom,
                    'commission_valid_until' => now()->addDays(max(1, (int) $partner->commission_duration_days)),
                    'locked_at' => now(),
                    'metadata' => [
                        'reason' => $reason,
                        'assigned_by_admin_id' => $admin->id,
                        'source_transaction_id' => $transaction->id,
                        'assignment_revision' => 1,
                    ],
                ]);
            } elseif ($attribution->partner_id !== $partner->id) {
                $metadata = $attribution->metadata ?? [];
                $metadata['assignment_history'][] = [
                    'from_partner_id' => $attribution->partner_id,
                    'to_partner_id' => $partner->id,
                    'transaction_id' => $transaction->id,
                    'admin_id' => $admin->id,
                    'reason' => $reason,
                    'changed_at' => now()->toIso8601String(),
                ];
                $metadata['assignment_revision'] = max(0, (int) ($metadata['assignment_revision'] ?? 0)) + 1;
                $attribution->update([
                    'partner_id' => $partner->id,
                    'campaign_id' => null,
                    'attribution_method' => 'manual_admin',
                    'referral_code' => $partner->referral_code,
                    'commission_valid_from' => $transaction->created_at ?? now(),
                    'commission_valid_until' => now()->addDays(max(1, (int) $partner->commission_duration_days)),
                    'locked_at' => now(),
                    'metadata' => $metadata,
                ]);
            }

            $result = $this->allocations->allocateFromTransaction($transaction);
            $earning = $result['partner_earning'];
            if (! $earning || $earning->partner_id !== $partner->id) {
                throw ValidationException::withMessages([
                    'transaction_id' => ['The transaction is outside this partner’s eligible agreement or commission period. No money was posted.'],
                ]);
            }

            $this->audit->record(
                $oldPartnerId && $oldPartnerId !== $partner->id
                    ? 'partner.transaction_reassigned'
                    : 'partner.transaction_assigned',
                $admin,
                $partner->user,
                $earning,
                [],
                [
                    'old_partner_id' => $oldPartnerId,
                    'old_partner_amount_minor' => $oldAmount,
                    'partner_id' => $partner->id,
                    'transaction_id' => $transaction->id,
                    'partner_amount_minor' => $earning->partner_amount_minor,
                ],
                ['reason' => $reason, 'attribution_id' => $attribution->id]
            );

            if ($oldPartner && $oldPartnerId !== $partner->id) {
                $this->audit->record(
                    'partner.transaction_reassigned_away',
                    $admin,
                    $oldPartner->user,
                    $existingEarning,
                    ['partner_id' => $oldPartnerId, 'partner_amount_minor' => $oldAmount],
                    ['partner_id' => $partner->id, 'partner_amount_minor' => $earning->partner_amount_minor],
                    ['reason' => $reason, 'transaction_id' => $transaction->id]
                );
            }

            return $earning;
        });
    }

    /** @return array<string, int|string|null> */
    public function preview(PaymentTransaction $transaction, Partner $partner): array
    {
        $transaction->loadMissing(['user', 'partnerEarnings.partner']);
        $old = $transaction->partnerEarnings->first(fn (PartnerEarning $earning): bool => $earning->status !== 'reversed');
        $allocation = $this->allocations->calculate($transaction);
        $rateBps = $partner->rateFor((string) $transaction->type, null, $transaction->created_at ?? now());
        $newAmount = $this->policy->paysFor($partner, $transaction)
            ? MoneyService::share((int) $allocation['platform_before_partner_minor'], $rateBps)
            : 0;

        return [
            'current_partner' => $old?->partner?->display_name ?? 'Unattributed',
            'transaction_amount_minor' => (int) $allocation['gross_minor'],
            'old_commission_minor' => (int) ($old?->partner_amount_minor ?? 0),
            'new_commission_minor' => $newAmount,
            'financial_effect_minor' => $newAmount - (int) ($old?->partner_amount_minor ?? 0),
        ];
    }

    private function assertReassignmentCanBeReversed(PartnerEarning $earning): void
    {
        if (! in_array($earning->status, ['pending', 'available'], true)) {
            throw ValidationException::withMessages([
                'transaction_id' => ['This commission is already reserved, paid, or otherwise closed and needs finance review.'],
            ]);
        }
        $balances = app(PartnerWalletService::class)->balances($earning->user);
        $bucket = $earning->status === 'pending' ? 'pending_minor' : 'available_minor';
        $remaining = max(0, (int) $earning->partner_amount_minor - (int) data_get($earning->metadata, 'partner_reversed_minor', 0));
        if ((int) ($balances[$bucket] ?? 0) < $remaining) {
            throw ValidationException::withMessages([
                'transaction_id' => ['The old commission is no longer fully present in its wallet bucket. Reassignment was stopped.'],
            ]);
        }
    }
}
