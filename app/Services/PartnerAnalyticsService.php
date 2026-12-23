<?php

namespace App\Services;

use App\Models\Partner;
use App\Models\PartnerAttribution;
use App\Models\PartnerEarning;
use App\Models\PartnerReferralEvent;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class PartnerAnalyticsService
{
    public function __construct(private readonly PartnerWalletService $wallets) {}

    /** @return array<string, int|float|string|array> */
    public function summary(
        Partner $partner,
        ?CarbonInterface $from = null,
        ?CarbonInterface $until = null
    ): array {
        $earningsQuery = PartnerEarning::query()
            ->where('partner_id', $partner->id);
        $attributionsQuery = PartnerAttribution::query()->where('partner_id', $partner->id);
        $eventsQuery = PartnerReferralEvent::query()->where('partner_id', $partner->id);

        $this->applyPeriod($earningsQuery, 'earned_at', $from, $until);
        $this->applyPeriod($attributionsQuery, 'attributed_at', $from, $until);
        $this->applyPeriod($eventsQuery, 'occurred_at', $from, $until);

        $earnings = $earningsQuery->get([
            'viewer_user_id',
            'gross_amount_minor', 'gross_amount',
            'commissionable_amount_minor', 'commissionable_amount',
            'partner_amount_minor', 'partner_amount',
            'partner_rate_bps', 'status', 'metadata',
        ]);
        $activeEarnings = $earnings->whereNotIn('status', ['reversed']);
        $balance = $this->wallets->balances($partner->user);
        $referralVisits = (clone $eventsQuery)->where('event_type', 'visit')->count();
        $uniqueVisitors = (clone $eventsQuery)
            ->where('event_type', 'visit')
            ->whereNotNull('visitor_key')
            ->distinct()
            ->count('visitor_key');
        $registrations = $attributionsQuery->count();
        $payingViewers = $activeEarnings->pluck('viewer_user_id')->filter()->unique()->count();
        $transactions = $activeEarnings->count();
        $grossRevenue = $this->sumCanonical($earnings, 'gross_amount_minor', 'gross_amount');
        $commissionableRevenue = $this->sumCanonical($earnings, 'commissionable_amount_minor', 'commissionable_amount');
        $refunds = $earnings->sum(fn (PartnerEarning $earning): int => max(
            0,
            (int) data_get($earning->metadata, 'reversed_refund_minor', 0)
        ));
        $commissionReversed = $activeEarnings->sum(fn (PartnerEarning $earning): int => max(
            0,
            (int) data_get($earning->metadata, 'partner_reversed_minor', 0)
        ));
        $commissionEarned = max(
            0,
            $this->sumCanonical($activeEarnings, 'partner_amount_minor', 'partner_amount') - $commissionReversed
        );
        $netCommissionableRevenue = max(0, $commissionableRevenue - $refunds);
        $lifetimeEarnings = $this->lifetimeEarnings($partner);

        return [
            'referral_visits' => $referralVisits,
            'unique_referral_visitors' => $uniqueVisitors,
            'registrations' => $registrations,
            'referred_users' => $registrations,
            'paying_viewers' => $payingViewers,
            'paying_users' => $payingViewers,
            'non_paying_users' => max(0, $registrations - $payingViewers),
            'successful_transactions' => $transactions,
            'transactions' => $transactions,
            'gross_referred_revenue_minor' => $grossRevenue,
            'refunded_revenue_minor' => $refunds,
            'net_commissionable_revenue_minor' => $netCommissionableRevenue,
            'revenue_generated_minor' => $netCommissionableRevenue,
            'commission_earned_minor' => $commissionEarned,
            'pending_commission_minor' => (int) ($balance['pending_minor'] ?? 0),
            'approved_commission_minor' => (int) (($balance['available_minor'] ?? 0) + ($balance['reserved_minor'] ?? 0) + ($balance['paid_minor'] ?? 0)),
            'available_balance_minor' => (int) ($balance['available_minor'] ?? 0),
            'reserved_balance_minor' => (int) ($balance['reserved_minor'] ?? 0),
            'total_paid_minor' => (int) ($balance['paid_minor'] ?? 0),
            'lifetime_earnings_minor' => $lifetimeEarnings,
            'registration_conversion_rate' => $this->percentage($registrations, $uniqueVisitors),
            'payment_conversion_rate' => $this->percentage($payingViewers, $registrations),
            'click_to_pay_conversion_rate' => $this->percentage($payingViewers, $uniqueVisitors),
            // Backward-compatible alias used by the current partner portal.
            'conversion_rate' => $this->percentage($payingViewers, $registrations),
            'average_revenue_per_paying_viewer_minor' => $payingViewers > 0
                ? intdiv($netCommissionableRevenue, $payingViewers)
                : 0,
            'average_transactions_per_paying_viewer' => $payingViewers > 0
                ? round($transactions / $payingViewers, 2)
                : 0,
            'average_revenue_per_referred_user_minor' => $registrations > 0
                ? intdiv($netCommissionableRevenue, $registrations)
                : 0,
            'average_commission_per_paying_user_minor' => $payingViewers > 0
                ? intdiv($commissionEarned, $payingViewers)
                : 0,
            'new_users_today' => $partner->attributions()->where('attributed_at', '>=', now()->startOfDay())->count(),
            'new_users_this_week' => $partner->attributions()->where('attributed_at', '>=', now()->startOfWeek())->count(),
            'new_users_this_month' => $partner->attributions()->where('attributed_at', '>=', now()->startOfMonth())->count(),
            'attribution' => [
                'open_clicks' => $partner->referralEvents()->where('attribution_status', 'open')->count(),
                'recovered_registrations' => $partner->attributions()->where('attribution_method', 'ip_fallback')->count(),
                'ambiguous_events' => $partner->referralEvents()->where('attribution_status', 'ambiguous')->count(),
            ],
            'rate_breakdown' => $activeEarnings
                ->groupBy('partner_rate_bps')
                ->map(fn (Collection $rows, int|string $rate): array => [
                    'rate_bps' => (int) $rate,
                    'transactions' => $rows->count(),
                    'commission_minor' => $this->sumCanonical($rows, 'partner_amount_minor', 'partner_amount'),
                ])->values()->all(),
        ];
    }

    /** @return Collection<int, array<string, int|string>> */
    public function daily(Partner $partner, int $days = 30): Collection
    {
        $days = max(7, min(365, $days));
        $from = now()->subDays($days - 1)->startOfDay();
        $events = $partner->referralEvents()->where('occurred_at', '>=', $from)->get();
        $earnings = $partner->earnings()
            ->where('earned_at', '>=', $from)
            ->get();

        return collect(range(0, $days - 1))->map(function (int $offset) use ($from, $events, $earnings): array {
            $date = $from->copy()->addDays($offset)->toDateString();
            $dayEvents = $events->filter(fn (PartnerReferralEvent $event): bool => $event->occurred_at?->toDateString() === $date);
            $dayAllEarnings = $earnings->filter(fn (PartnerEarning $earning): bool => $earning->earned_at?->toDateString() === $date);
            $dayEarnings = $dayAllEarnings->whereNotIn('status', ['reversed']);
            $refunds = (int) $dayAllEarnings->sum(fn (PartnerEarning $earning): int => max(
                0,
                (int) data_get($earning->metadata, 'reversed_refund_minor', 0)
            ));
            $commissionReversed = (int) $dayEarnings->sum(fn (PartnerEarning $earning): int => max(
                0,
                (int) data_get($earning->metadata, 'partner_reversed_minor', 0)
            ));

            return [
                'date' => $date,
                'visits' => $dayEvents->where('event_type', 'visit')->count(),
                'unique_visitors' => $dayEvents->where('event_type', 'visit')->pluck('visitor_key')->filter()->unique()->count(),
                'registrations' => $dayEvents->where('event_type', 'registration')->count(),
                'paying_viewers' => $dayEarnings->pluck('viewer_user_id')->filter()->unique()->count(),
                'transactions' => $dayEarnings->count(),
                'revenue_generated_minor' => max(0, $this->sumCanonical($dayAllEarnings, 'commissionable_amount_minor', 'commissionable_amount') - $refunds),
                'commission_minor' => max(0, $this->sumCanonical($dayEarnings, 'partner_amount_minor', 'partner_amount') - $commissionReversed),
            ];
        });
    }

    public function canonicalAmount(mixed $minor, mixed $legacyMajor): int
    {
        $minor = (int) $minor;
        $legacyMajor = (float) $legacyMajor;

        return $minor !== 0 || $legacyMajor == 0.0 ? $minor : (int) round($legacyMajor);
    }

    private function sumCanonical(Collection $rows, string $minorColumn, string $majorColumn): int
    {
        return (int) $rows->sum(fn ($row): int => $this->canonicalAmount(
            data_get($row, $minorColumn),
            data_get($row, $majorColumn)
        ));
    }

    private function lifetimeEarnings(Partner $partner): int
    {
        $earnings = $partner->earnings()->whereNotIn('status', ['reversed'])->get([
            'partner_amount_minor', 'partner_amount', 'metadata',
        ]);

        return max(0, $this->sumCanonical($earnings, 'partner_amount_minor', 'partner_amount')
            - (int) $earnings->sum(fn (PartnerEarning $earning): int => (int) data_get(
                $earning->metadata,
                'partner_reversed_minor',
                0
            )));
    }

    private function percentage(int $numerator, int $denominator): float
    {
        return $denominator > 0 ? round(($numerator / $denominator) * 100, 2) : 0.0;
    }

    private function applyPeriod(
        Builder $query,
        string $column,
        ?CarbonInterface $from,
        ?CarbonInterface $until
    ): void {
        if ($from) {
            $query->where($column, '>=', $from);
        }
        if ($until) {
            $query->where($column, '<=', $until);
        }
    }
}
