<?php

namespace App\Services;

use App\Models\CreatorLedgerEntry;
use App\Models\CreatorWallet;
use App\Models\Partner;
use App\Models\PartnerEarning;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PartnerWalletService
{
    public function __construct(
        private readonly CreatorWalletService $wallets,
        private readonly CreatorAuditService $audit
    ) {}

    public function wallet(User $user): CreatorWallet
    {
        return $this->wallets->wallet($user);
    }

    public function balances(User $user): array
    {
        $wallet = $this->wallet($user);
        $sums = $this->partnerEntries($wallet)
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

    public function postCommission(User $user, PartnerEarning $earning): void
    {
        $amount = (int) $earning->partner_amount_minor;
        if ($amount <= 0) {
            return;
        }

        $this->wallets->post(
            $user,
            $amount,
            'partner_commission',
            'pending',
            'partner-earning:'.$earning->id,
            PartnerEarning::class,
            $earning->id,
            'Partner commission generated from a settled NaraBox transaction.',
            $earning->metadata ?? [],
            null,
            $earning->available_at
        );
    }

    public function markAvailable(): int
    {
        $earnings = PartnerEarning::query()
            ->where('status', 'pending')
            ->whereNotNull('available_at')
            ->where('available_at', '<=', now())
            // Earnings of a partner under review stay pending until an admin
            // clears the review.
            ->whereHas('partner', fn ($query) => $query->whereNull('earnings_review_at'))
            ->get();
        $count = 0;

        foreach ($earnings as $earning) {
            DB::transaction(function () use ($earning, &$count): void {
                $locked = PartnerEarning::query()->lockForUpdate()->find($earning->id);
                if (! $locked || $locked->status !== 'pending') {
                    return;
                }
                $locked->update(['status' => 'available']);
                $this->makeAvailable($locked->user, $locked);
                $count++;
            });
        }

        return $count;
    }

    /**
     * Release all pending earnings for one partner immediately, overriding the
     * normal payout hold. The ledger movement is idempotent per earning.
     *
     * @return array{count:int, amount_minor:int}
     */
    public function releasePendingForPartner(Partner $partner, User $admin): array
    {
        if (! $admin->isAdmin()) {
            throw ValidationException::withMessages([
                'earnings' => ['Only an administrator can release pending partner earnings.'],
            ]);
        }

        $count = 0;
        $amountMinor = 0;
        PartnerEarning::query()
            ->where('partner_id', $partner->id)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get()
            ->each(function (PartnerEarning $earning) use ($partner, $admin, &$count, &$amountMinor): void {
                DB::transaction(function () use ($earning, $partner, $admin, &$count, &$amountMinor): void {
                    $locked = PartnerEarning::query()->lockForUpdate()->find($earning->id);
                    if (! $locked || $locked->status !== 'pending') {
                        return;
                    }

                    $amount = max(0, (int) $locked->partner_amount_minor);
                    $metadata = $locked->metadata ?? [];
                    $metadata['manual_release'] = [
                        'admin_id' => $admin->id,
                        'released_at' => now()->toIso8601String(),
                        'reason' => 'Admin approved immediate partner settlement.',
                    ];
                    $locked->update([
                        'status' => 'available',
                        'available_at' => now(),
                        'metadata' => $metadata,
                    ]);
                    if ($amount > 0) {
                        $this->makeAvailable($locked->user, $locked);
                    }
                    $this->audit->record(
                        'partner.pending_earnings_released',
                        $admin,
                        $partner->user,
                        $locked,
                        ['status' => 'pending'],
                        ['status' => 'available', 'amount_minor' => $amount, 'manual_release' => true]
                    );
                    $count++;
                    $amountMinor += $amount;
                });
            });

        return ['count' => $count, 'amount_minor' => $amountMinor];
    }

    /**
     * Take back one commission that has not been paid out, for example one that
     * came from fake sign-ups. The entry stays in the partner's list as reversed.
     */
    public function rejectEarning(PartnerEarning $earning, User $admin, string $reason): PartnerEarning
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => ['Say why this commission is being taken back.']]);
        }

        return DB::transaction(function () use ($earning, $admin, $reason): PartnerEarning {
            $locked = PartnerEarning::query()->lockForUpdate()->findOrFail($earning->id);
            if (! in_array($locked->status, ['pending', 'available'], true)) {
                throw ValidationException::withMessages([
                    'earning' => ['Only a pending or available commission can be taken back.'],
                ]);
            }

            $metadata = $locked->metadata ?? [];
            $amount = max(0, (int) $locked->partner_amount_minor - (int) ($metadata['partner_reversed_minor'] ?? 0));
            $bucket = $locked->status;
            if ((int) ($this->balances($locked->user)[$bucket.'_minor'] ?? 0) < $amount) {
                throw ValidationException::withMessages([
                    'earning' => ['This commission has already been reserved for a withdrawal. Settle that withdrawal first.'],
                ]);
            }

            if ($amount > 0) {
                $key = 'partner-earning-rejected:'.$locked->id;
                $this->wallets->post(
                    $locked->user, -$amount, 'partner_earning_reversal', $bucket, $key.':debit',
                    PartnerEarning::class, $locked->id, 'Commission not approved after review.'
                );
                $this->wallets->post(
                    $locked->user, $amount, 'partner_earning_reversal', 'reversed', $key.':record',
                    PartnerEarning::class, $locked->id, 'Recorded commission not approved after review.'
                );
            }

            $metadata['partner_reversed_minor'] = (int) $locked->partner_amount_minor;
            $metadata['review_rejected'] = ['admin_id' => $admin->id, 'at' => now()->toIso8601String()];
            $locked->update(['status' => 'reversed', 'reversed_at' => now(), 'metadata' => $metadata]);
            $this->audit->record(
                'partner.earning_rejected', $admin, $locked->user, $locked,
                ['status' => $bucket],
                ['status' => 'reversed', 'amount_minor' => $amount],
                ['reason' => $reason]
            );

            return $locked->refresh();
        });
    }

    public function makeAvailable(User $user, PartnerEarning $earning): void
    {
        $amount = (int) $earning->partner_amount_minor;
        if ($amount <= 0) {
            return;
        }

        DB::transaction(function () use ($user, $earning, $amount): void {
            $this->wallets->post(
                $user,
                -$amount,
                'partner_earning_release',
                'pending',
                'partner-earning:'.$earning->id.':pending-release',
                PartnerEarning::class,
                $earning->id,
                'Pending partner commission released.'
            );
            $this->wallets->post(
                $user,
                $amount,
                'partner_earning_release',
                'available',
                'partner-earning:'.$earning->id.':available-credit',
                PartnerEarning::class,
                $earning->id,
                'Partner commission is available.'
            );
        });
    }

    public function reverse(User $user, PartnerEarning $earning, int $refundMinor, string $reference): void
    {
        if ($refundMinor <= 0 || trim($reference) === '') {
            throw new \InvalidArgumentException('A positive refund amount and provider reference are required.');
        }

        DB::transaction(function () use ($user, $earning, $refundMinor, $reference): void {
            $locked = PartnerEarning::query()->lockForUpdate()->findOrFail($earning->id);
            $metadata = $locked->metadata ?? [];
            $gross = max(1, (int) $locked->gross_amount_minor);
            $priorRefund = max(0, (int) ($metadata['reversed_refund_minor'] ?? 0));
            $targetRefund = min($gross, $priorRefund + $refundMinor);
            $targetReversal = $targetRefund >= $gross
                ? (int) $locked->partner_amount_minor
                : intdiv((int) $locked->partner_amount_minor * $targetRefund, $gross);
            $alreadyReversed = max(0, (int) ($metadata['partner_reversed_minor'] ?? 0));
            $reversal = max(0, $targetReversal - $alreadyReversed);
            if ($reversal === 0) {
                return;
            }

            $bucket = $locked->status === 'pending' ? 'pending' : 'available';
            $key = 'partner-refund:'.$locked->transaction_id.':'.hash('sha256', $reference);
            $this->wallets->post(
                $user,
                -$reversal,
                'partner_earning_reversal',
                $bucket,
                $key.':debit',
                PartnerEarning::class,
                $locked->id,
                'Partner commission reversed after a payment refund.',
                ['refund_reference' => $reference, 'refund_amount_minor' => $refundMinor]
            );
            $this->wallets->post(
                $user,
                $reversal,
                'partner_earning_reversal',
                'reversed',
                $key.':record',
                PartnerEarning::class,
                $locked->id,
                'Recorded partner commission reversal.',
                ['refund_reference' => $reference, 'refund_amount_minor' => $refundMinor]
            );

            $metadata['reversed_refund_minor'] = $targetRefund;
            $metadata['partner_reversed_minor'] = $targetReversal;
            $metadata['last_refund_reference'] = $reference;
            $locked->update([
                'status' => $targetReversal >= (int) $locked->partner_amount_minor ? 'reversed' : $locked->status,
                'reversed_at' => $targetReversal >= (int) $locked->partner_amount_minor ? now() : null,
                'metadata' => $metadata,
            ]);
        });
    }

    public function adjust(
        Partner $partner,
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

        return DB::transaction(function () use ($partner, $signedAmountMinor, $reason, $internalNote, $admin, $category, $reference): CreatorLedgerEntry {
            $wallet = CreatorWallet::query()->where('user_id', $partner->user_id)->lockForUpdate()->first()
                ?: $this->wallet($partner->user);
            $before = (int) $this->partnerEntries($wallet)->where('bucket', 'available')->sum('amount_minor');
            if ($signedAmountMinor < 0 && $before < abs($signedAmountMinor)) {
                throw ValidationException::withMessages([
                    'amount' => ['A debit cannot exceed the available partner balance.'],
                ]);
            }

            $entry = $this->wallets->post(
                $partner->user,
                $signedAmountMinor,
                $signedAmountMinor > 0 ? 'manual_adjustment_credit' : 'manual_adjustment_debit',
                'available',
                'partner-adjustment:'.($reference ?: Str::uuid()),
                'partner_adjustment',
                $reference ?: (string) Str::uuid(),
                $reason,
                array_filter(['category' => $category, 'internal_note' => $internalNote]),
                $admin
            );
            $after = $before + $signedAmountMinor;

            $this->audit->record(
                $signedAmountMinor > 0 ? 'partner.manual_credit' : 'partner.manual_debit',
                $admin,
                $partner->user,
                $entry,
                ['available_balance_minor' => $before],
                ['available_balance_minor' => $after, 'amount_minor' => $signedAmountMinor],
                ['reason' => $reason, 'internal_note' => $internalNote]
            );

            return $entry;
        });
    }

    public function reserve(User $user, int $amountMinor, string $reference): void
    {
        DB::transaction(function () use ($user, $amountMinor, $reference): void {
            $wallet = CreatorWallet::query()->where('user_id', $user->id)->lockForUpdate()->first()
                ?: $this->wallet($user);
            if ($wallet->status !== 'active') {
                throw ValidationException::withMessages(['amount' => ['Partner withdrawals are unavailable while the wallet is on hold.']]);
            }

            $available = (int) $this->partnerEntries($wallet)
                ->where('bucket', 'available')
                ->sum('amount_minor');
            if ($available < $amountMinor) {
                throw ValidationException::withMessages(['amount' => ['Insufficient available partner balance.']]);
            }

            $this->wallets->post(
                $user, -$amountMinor, 'partner_withdrawal_reservation', 'available',
                'partner-withdrawal:'.$reference.':available-debit',
                'partner_withdrawal', $reference
            );
            $this->wallets->post(
                $user, $amountMinor, 'partner_withdrawal_reservation', 'reserved',
                'partner-withdrawal:'.$reference.':reserved-credit',
                'partner_withdrawal', $reference
            );
        });
    }

    public function completeReservation(User $user, int $amountMinor, string $reference): void
    {
        $this->completeReservationWithFee($user, $amountMinor, 0, $reference);
    }

    public function completeReservationWithFee(User $user, int $amountMinor, int $feeMinor, string $reference): void
    {
        DB::transaction(function () use ($user, $amountMinor, $feeMinor, $reference): void {
            $this->wallets->post(
                $user, -$amountMinor, 'partner_withdrawal_completion', 'reserved',
                'partner-withdrawal:'.$reference.':reserved-debit', 'partner_withdrawal', $reference
            );
            $this->wallets->post(
                $user, $amountMinor, 'partner_withdrawal_completion', 'paid',
                'partner-withdrawal:'.$reference.':paid-credit', 'partner_withdrawal', $reference
            );
            if ($feeMinor > 0) {
                $this->wallets->post(
                    $user,
                    -$feeMinor,
                    'withdrawal_fee',
                    'paid',
                    'partner-withdrawal:'.$reference.':fee',
                    'partner_withdrawal',
                    $reference,
                    'Partner withdrawal processing fee retained by NaraBox.',
                    ['fee_amount_minor' => $feeMinor]
                );
            }
        });
    }

    public function releaseReservation(User $user, int $amountMinor, string $reference): void
    {
        DB::transaction(function () use ($user, $amountMinor, $reference): void {
            $reserved = (int) $this->partnerEntries($this->wallet($user))
                ->where('bucket', 'reserved')
                ->where('reference_type', 'partner_withdrawal')
                ->where('reference_id', $reference)
                ->sum('amount_minor');
            if ($reserved <= 0) {
                return;
            }

            $this->wallets->post(
                $user, -$amountMinor, 'partner_withdrawal_release', 'reserved',
                'partner-withdrawal:'.$reference.':release-reserved', 'partner_withdrawal', $reference
            );
            $this->wallets->post(
                $user, $amountMinor, 'partner_withdrawal_release', 'available',
                'partner-withdrawal:'.$reference.':release-available', 'partner_withdrawal', $reference
            );
        });
    }

    private function partnerEntries(CreatorWallet $wallet): \Illuminate\Database\Eloquent\Builder
    {
        return CreatorLedgerEntry::query()
            ->where('wallet_id', $wallet->id)
            ->where('status', 'posted')
            ->whereIn('reference_type', [PartnerEarning::class, 'partner_withdrawal', 'partner_adjustment']);
    }
}
