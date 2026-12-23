<?php

namespace App\Services;

use App\Models\Partner;
use App\Models\PartnerCampaign;
use App\Models\PartnerCommissionOverride;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PartnerAdministrationService
{
    public function __construct(private readonly CreatorAuditService $audit) {}

    public function suspend(Partner $partner, User $admin, string $reason): Partner
    {
        return DB::transaction(function () use ($partner, $admin, $reason): Partner {
            $before = $partner->only(['status', 'suspended_at', 'suspended_by', 'suspension_reason']);
            $partner->update([
                'status' => 'suspended',
                'suspended_at' => now(),
                'suspended_by' => $admin->id,
                'suspension_reason' => $reason,
            ]);
            $this->audit->record(
                'partner.suspended',
                $admin,
                $partner->user,
                $partner,
                $before,
                $partner->only(['status', 'suspended_at', 'suspended_by', 'suspension_reason']),
                ['reason' => $reason]
            );

            return $partner->refresh();
        });
    }

    public function resume(Partner $partner, User $admin, string $reason): Partner
    {
        return DB::transaction(function () use ($partner, $admin, $reason): Partner {
            $before = $partner->only(['status', 'suspended_at', 'suspended_by', 'suspension_reason']);
            $partner->update([
                'status' => 'active',
                'suspended_at' => null,
                'suspended_by' => null,
                'suspension_reason' => null,
            ]);
            $this->audit->record(
                'partner.resumed',
                $admin,
                $partner->user,
                $partner,
                $before,
                $partner->only(['status', 'suspended_at', 'suspended_by', 'suspension_reason']),
                ['reason' => $reason]
            );

            return $partner->refresh();
        });
    }

    /**
     * Change a partner's rate for a while, or until an admin ends it.
     *
     * With $replace, any change that is already running or scheduled for the
     * same payments is ended first, so a reduction can follow a boost at once.
     */
    public function createCommissionOverride(
        Partner $partner,
        User $admin,
        int $percentageBps,
        CarbonInterface $startsAt,
        ?CarbonInterface $endsAt,
        string $reason,
        ?string $transactionType = null,
        ?string $partnerNote = null,
        bool $replace = false,
        ?string $kind = null
    ): PartnerCommissionOverride {
        if ($endsAt && $endsAt->lte($startsAt)) {
            throw ValidationException::withMessages(['ends_at' => ['The rate must end after it starts.']]);
        }
        $percentageBps = max(0, min(10000, $percentageBps));
        $transactionType = $transactionType ? strtoupper($transactionType) : null;

        return DB::transaction(function () use (
            $partner, $admin, $percentageBps, $startsAt, $endsAt, $reason, $transactionType, $partnerNote, $replace, $kind
        ): PartnerCommissionOverride {
            Partner::query()->whereKey($partner->id)->lockForUpdate()->first();
            $overlapping = $partner->commissionOverrides()
                ->open($startsAt)
                ->when($endsAt, fn (Builder $query) => $query->where('starts_at', '<=', $endsAt))
                ->when($transactionType, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                    ->whereNull('transaction_type')->orWhere('transaction_type', $transactionType)))
                ->get();

            if ($overlapping->isNotEmpty() && ! $replace) {
                throw ValidationException::withMessages([
                    'starts_at' => ['Another rate change already covers this period. End it first, or choose to replace it.'],
                ]);
            }
            foreach ($overlapping as $existing) {
                $this->endCommissionOverride($existing, $admin, 'Replaced by a new rate: '.$reason);
            }

            $override = $partner->commissionOverrides()->create([
                'percentage_bps' => $percentageBps,
                'transaction_type' => $transactionType,
                'kind' => $kind ?? ($percentageBps >= $partner->standardRateFor($transactionType ?? 'SUBSCRIPTION')
                    ? PartnerCommissionOverride::BOOST
                    : PartnerCommissionOverride::REDUCTION),
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => 'active',
                'reason' => $reason,
                'partner_note' => $partnerNote,
                'created_by' => $admin->id,
            ]);
            $this->audit->record(
                'partner.commission_override_created',
                $admin,
                $partner->user,
                $override,
                [],
                $override->only([
                    'percentage_bps', 'transaction_type', 'kind', 'starts_at', 'ends_at', 'status', 'reason',
                ])
            );

            return $override;
        });
    }

    /**
     * End a boost or a reduction now. The partner goes back to the standard
     * rate for new payments; payments started earlier keep the rate they had.
     */
    public function endCommissionOverride(
        PartnerCommissionOverride $override,
        ?User $admin,
        string $reason
    ): PartnerCommissionOverride {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => ['Say why this rate is ending.']]);
        }

        return DB::transaction(function () use ($override, $admin, $reason): PartnerCommissionOverride {
            $locked = PartnerCommissionOverride::query()->lockForUpdate()->findOrFail($override->id);
            if (! in_array($locked->state(), ['running', 'scheduled'], true)) {
                return $locked;
            }

            $before = $locked->only(['status', 'ends_at', 'ended_at']);
            $locked->update([
                'status' => $locked->state() === 'scheduled' ? 'cancelled' : 'ended',
                'ended_at' => now(),
                'ended_by' => $admin?->id,
                'end_reason' => $reason,
            ]);
            $this->audit->record(
                'partner.commission_override_ended',
                $admin,
                $locked->partner->user,
                $locked,
                $before,
                $locked->only(['status', 'ended_at']),
                ['reason' => $reason, 'percentage_bps' => $locked->percentage_bps]
            );

            return $locked;
        });
    }

    /** Null follows the programme rule set in the finance settings. */
    public function setCommissionScope(Partner $partner, User $admin, ?string $scope, string $reason): Partner
    {
        if ($scope !== null && ! in_array($scope, [
            PartnerCommissionPolicy::FIRST_PAYMENT, PartnerCommissionPolicy::ALL_PAYMENTS,
        ], true)) {
            throw ValidationException::withMessages(['scope' => ['Choose which payments this partner earns on.']]);
        }

        return $this->change($partner, $admin, 'partner.commission_scope_changed', ['commission_scope' => $scope], $reason);
    }

    /** Pending earnings stop being released until the review is closed. */
    public function startEarningsReview(Partner $partner, User $admin, string $reason): Partner
    {
        return $this->change($partner, $admin, 'partner.earnings_review_started', [
            'earnings_review_at' => now(),
            'earnings_review_by' => $admin->id,
            'earnings_review_reason' => $reason,
        ], $reason);
    }

    public function endEarningsReview(Partner $partner, User $admin, string $reason): Partner
    {
        return $this->change($partner, $admin, 'partner.earnings_review_ended', [
            'earnings_review_at' => null,
            'earnings_review_by' => null,
            'earnings_review_reason' => null,
        ], $reason);
    }

    /** Null removes the campaign's own rate, so it follows the partner's rate. */
    public function setCampaignRate(PartnerCampaign $campaign, User $admin, ?int $percentageBps, string $reason): PartnerCampaign
    {
        return DB::transaction(function () use ($campaign, $admin, $percentageBps, $reason): PartnerCampaign {
            $before = $campaign->only(['commission_bps', 'commission_approved_at']);
            $campaign->update([
                'commission_bps' => $percentageBps === null ? null : max(0, min(10000, $percentageBps)),
                'commission_approved_at' => $percentageBps === null ? null : now(),
                'commission_approved_by' => $percentageBps === null ? null : $admin->id,
            ]);
            $this->audit->record(
                'partner.campaign_rate_changed',
                $admin,
                $campaign->partner->user,
                $campaign,
                $before,
                $campaign->only(['commission_bps', 'commission_approved_at']),
                ['reason' => $reason]
            );

            return $campaign->refresh();
        });
    }

    /** @param array<string, mixed> $values */
    private function change(Partner $partner, User $admin, string $event, array $values, string $reason): Partner
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => ['A reason is required.']]);
        }

        return DB::transaction(function () use ($partner, $admin, $event, $values, $reason): Partner {
            $before = $partner->only(array_keys($values));
            $partner->update($values);
            $this->audit->record(
                $event, $admin, $partner->user, $partner,
                $before, $partner->only(array_keys($values)), ['reason' => $reason]
            );

            return $partner->refresh();
        });
    }
}
