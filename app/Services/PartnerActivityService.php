<?php

namespace App\Services;

use App\Models\FinancialSetting;
use App\Models\Partner;
use App\Models\PartnerCommissionOverride;

/**
 * The published rule for partners who stop bringing people in: after a set
 * number of days without a new sign-up they move to a lower rate, and the next
 * sign-up puts them straight back. Off until both settings are filled in.
 */
class PartnerActivityService
{
    public function __construct(private readonly PartnerAdministrationService $administration) {}

    /** @return array{lowered:int, restored:int} */
    public function apply(): array
    {
        $settings = FinancialSetting::current();
        $days = (int) ($settings?->partner_inactive_after_days ?? 0);
        $rateBps = $settings?->partner_inactive_rate_bps;
        $enabled = $days > 0 && $rateBps !== null;
        $result = ['lowered' => 0, 'restored' => 0];

        Partner::query()->active()->with('user')->chunkById(100, function ($partners) use ($enabled, $days, $rateBps, &$result): void {
            foreach ($partners as $partner) {
                $inactive = $enabled && $this->isInactive($partner, $days);
                $open = $partner->commissionOverrides()->open()->get();
                $current = $open->firstWhere('kind', PartnerCommissionOverride::INACTIVE);

                if ($current && ! $inactive) {
                    $this->administration->endCommissionOverride($current, null, 'The inactivity rule no longer applies.');
                    $result['restored']++;
                } elseif ($inactive && $open->isEmpty() && $partner->standardRateFor('SUBSCRIPTION') > $rateBps) {
                    // Any change an admin has set wins over the automatic rule.
                    $partner->commissionOverrides()->create([
                        'percentage_bps' => (int) $rateBps,
                        'kind' => PartnerCommissionOverride::INACTIVE,
                        'starts_at' => now(),
                        'status' => 'active',
                        'reason' => "No new sign-ups for {$days} days (programme rule).",
                        'partner_note' => "No new sign-ups for {$days} days. Your rate goes back up with your next sign-up.",
                    ]);
                    $result['lowered']++;
                }
            }
        });

        return $result;
    }

    /** Called when a partner brings in a new viewer. */
    public function welcomeBack(Partner $partner): void
    {
        $partner->commissionOverrides()->open()
            ->where('kind', PartnerCommissionOverride::INACTIVE)
            ->get()
            ->each(fn (PartnerCommissionOverride $row) => $this->administration
                ->endCommissionOverride($row, null, 'The partner brought in a new viewer.'));
    }

    private function isInactive(Partner $partner, int $days): bool
    {
        $since = now()->subDays($days);
        $started = $partner->agreement_start_at ?? $partner->approved_at ?? $partner->created_at;

        return $started !== null
            && $started->lt($since)
            && ! $partner->attributions()->where('attributed_at', '>=', $since)->exists();
    }
}
