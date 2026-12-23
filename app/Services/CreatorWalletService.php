<?php

namespace App\Services;

use App\Models\CreatorLedgerEntry;
use App\Models\CreatorWallet;
use App\Models\PartnerEarning;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreatorWalletService
{
    public function wallet(User $user, string $currency = 'UGX'): CreatorWallet
    {
        return CreatorWallet::firstOrCreate(
            ['user_id' => $user->id],
            ['currency' => strtoupper($currency), 'status' => 'active']
        );
    }

    public function post(
        User $user,
        int $amountMinor,
        string $entryType,
        string $bucket,
        string $idempotencyKey,
        ?string $referenceType = null,
        string|int|null $referenceId = null,
        ?string $description = null,
        array $metadata = [],
        ?User $createdBy = null,
        ?\DateTimeInterface $availableAt = null
    ): CreatorLedgerEntry {
        if ($amountMinor === 0) {
            throw new \InvalidArgumentException('Ledger entries cannot have a zero amount.');
        }

        return DB::transaction(function () use (
            $user,
            $amountMinor,
            $entryType,
            $bucket,
            $idempotencyKey,
            $referenceType,
            $referenceId,
            $description,
            $metadata,
            $createdBy,
            $availableAt
        ) {
            $existing = CreatorLedgerEntry::where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            $wallet = CreatorWallet::query()->where('user_id', $user->id)->lockForUpdate()->first()
                ?: $this->wallet($user);

            return CreatorLedgerEntry::create([
                'wallet_id' => $wallet->id,
                'user_id' => $user->id,
                'amount_minor' => $amountMinor,
                'currency' => $wallet->currency,
                'entry_type' => $entryType,
                'bucket' => $bucket,
                'status' => 'posted',
                'reference_type' => $referenceType,
                'reference_id' => $referenceId !== null ? (string) $referenceId : null,
                'idempotency_key' => $idempotencyKey,
                'description' => $description,
                'metadata' => $metadata ?: null,
                'available_at' => $availableAt,
                'created_by' => $createdBy?->id,
            ]);
        });
    }

    public function balances(User $user): array
    {
        $wallet = $this->wallet($user);
        $sums = CreatorLedgerEntry::query()
            ->where('wallet_id', $wallet->id)
            ->where('status', 'posted')
            ->whereNotIn('reference_type', [PartnerEarning::class, 'partner_withdrawal', 'partner_adjustment'])
            ->selectRaw('bucket, COALESCE(SUM(amount_minor), 0) AS total')
            ->groupBy('bucket')
            ->pluck('total', 'bucket');

        return [
            'currency' => $wallet->currency,
            'pending_minor' => (int) ($sums['pending'] ?? 0),
            'available_minor' => (int) ($sums['available'] ?? 0),
            'on_hold_minor' => (int) ($sums['on_hold'] ?? 0),
            'reserved_minor' => (int) ($sums['reserved'] ?? 0),
            'paid_minor' => (int) ($sums['paid'] ?? 0),
            'reversed_minor' => (int) ($sums['reversed'] ?? 0),
        ];
    }

    public function makeAvailable(User $user, int $amountMinor, string $reference, string $sourceType = 'earning'): void
    {
        DB::transaction(function () use ($user, $amountMinor, $reference, $sourceType) {
            $this->post(
                $user,
                -$amountMinor,
                'earning_release',
                'pending',
                "{$sourceType}:{$reference}:pending-release",
                $sourceType,
                $reference,
                'Pending creator earnings released.'
            );
            $this->post(
                $user,
                $amountMinor,
                'earning_release',
                'available',
                "{$sourceType}:{$reference}:available-credit",
                $sourceType,
                $reference,
                'Creator earnings are available.'
            );
        });
    }

    public function reserve(User $user, int $amountMinor, string $withdrawalReference): void
    {
        DB::transaction(function () use ($user, $amountMinor, $withdrawalReference) {
            $wallet = CreatorWallet::query()->where('user_id', $user->id)->lockForUpdate()->first()
                ?: $this->wallet($user);
            if ($wallet->status !== 'active') {
                throw ValidationException::withMessages([
                    'amount' => ['Withdrawals are unavailable while this creator wallet is on hold.'],
                ]);
            }
            $available = (int) CreatorLedgerEntry::where('wallet_id', $wallet->id)
                ->where('bucket', 'available')
                ->where('status', 'posted')
                ->whereNotIn('reference_type', [PartnerEarning::class, 'partner_withdrawal', 'partner_adjustment'])
                ->sum('amount_minor');
            if ($available < $amountMinor) {
                throw ValidationException::withMessages(['amount' => ['Insufficient available balance.']]);
            }

            $this->post(
                $user,
                -$amountMinor,
                'withdrawal_reservation',
                'available',
                "withdrawal:{$withdrawalReference}:available-debit",
                'creator_withdrawal',
                $withdrawalReference
            );
            $this->post(
                $user,
                $amountMinor,
                'withdrawal_reservation',
                'reserved',
                "withdrawal:{$withdrawalReference}:reserved-credit",
                'creator_withdrawal',
                $withdrawalReference
            );
        });
    }

    public function completeReservation(User $user, int $amountMinor, string $withdrawalReference): void
    {
        $this->completeReservationWithFee($user, $amountMinor, 0, $withdrawalReference);
    }

    public function completeReservationWithFee(User $user, int $amountMinor, int $feeMinor, string $withdrawalReference): void
    {
        DB::transaction(function () use ($user, $amountMinor, $feeMinor, $withdrawalReference) {
            $this->post(
                $user,
                -$amountMinor,
                'withdrawal_completion',
                'reserved',
                "withdrawal:{$withdrawalReference}:reserved-debit",
                'creator_withdrawal',
                $withdrawalReference
            );
            $this->post(
                $user,
                $amountMinor,
                'withdrawal_completion',
                'paid',
                "withdrawal:{$withdrawalReference}:paid-credit",
                'creator_withdrawal',
                $withdrawalReference
            );
            if ($feeMinor > 0) {
                $this->post(
                    $user,
                    -$feeMinor,
                    'withdrawal_fee',
                    'paid',
                    "withdrawal:{$withdrawalReference}:fee",
                    'creator_withdrawal',
                    $withdrawalReference,
                    'Creator withdrawal processing fee retained by NaraBox.',
                    ['fee_amount_minor' => $feeMinor]
                );
            }
        });
    }

    public function adjust(
        User $user,
        int $signedAmountMinor,
        string $reason,
        ?string $internalNote,
        User $admin,
        ?string $category = null,
        ?string $reference = null
    ): CreatorLedgerEntry {
        if ($signedAmountMinor === 0) {
            throw ValidationException::withMessages(['amount' => ['Enter a positive adjustment amount.']]);
        }

        return DB::transaction(function () use ($user, $signedAmountMinor, $reason, $internalNote, $admin, $category, $reference): CreatorLedgerEntry {
            $wallet = CreatorWallet::query()->where('user_id', $user->id)->lockForUpdate()->first()
                ?: $this->wallet($user);
            $available = (int) CreatorLedgerEntry::query()
                ->where('wallet_id', $wallet->id)
                ->where('status', 'posted')
                ->where('bucket', 'available')
                ->whereNotIn('reference_type', [PartnerEarning::class, 'partner_withdrawal', 'partner_adjustment'])
                ->sum('amount_minor');
            if ($signedAmountMinor < 0 && $available < abs($signedAmountMinor)) {
                throw ValidationException::withMessages([
                    'amount' => ['A debit cannot exceed the available creator balance.'],
                ]);
            }

            return $this->post(
                $user,
                $signedAmountMinor,
                $signedAmountMinor > 0 ? 'manual_adjustment_credit' : 'manual_adjustment_debit',
                'available',
                'creator-adjustment:'.($reference ?: \Illuminate\Support\Str::uuid()),
                'creator_adjustment',
                $reference ?: (string) \Illuminate\Support\Str::uuid(),
                $reason,
                array_filter(['category' => $category, 'internal_note' => $internalNote]),
                $admin
            );
        });
    }

    public function releaseReservation(User $user, int $amountMinor, string $withdrawalReference): void
    {
        DB::transaction(function () use ($user, $amountMinor, $withdrawalReference) {
            $reserved = CreatorLedgerEntry::where('user_id', $user->id)
                ->where('bucket', 'reserved')
                ->where('reference_type', 'creator_withdrawal')
                ->where('reference_id', $withdrawalReference)
                ->sum('amount_minor');
            if ((int) $reserved <= 0) {
                return;
            }

            $this->post(
                $user,
                -$amountMinor,
                'withdrawal_release',
                'reserved',
                "withdrawal:{$withdrawalReference}:release-reserved",
                'creator_withdrawal',
                $withdrawalReference
            );
            $this->post(
                $user,
                $amountMinor,
                'withdrawal_release',
                'available',
                "withdrawal:{$withdrawalReference}:release-available",
                'creator_withdrawal',
                $withdrawalReference
            );
        });
    }
}
