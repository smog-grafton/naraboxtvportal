<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FinancialSetting extends Model
{
    protected $fillable = [
        'currency',
        'commission_rate',
        'creator_hold_days',
        'min_withdrawal_amount',
        'auto_payout_enabled',
        'manual_payout_enabled',
        'unverified_creator_earns',
        'earnings_pending_until_approval',
        'unverified_earnings_policy',
        'refund_chargeback_policy',
        'iotec_disbursement_enabled',
        'pawapay_disbursement_enabled',
        'creator_share_bps',
        'platform_share_bps',
        'subscription_pool_bps',
        'settlement_frequency',
        'min_withdrawal_minor',
        'max_withdrawal_minor',
        'withdrawal_fee_minor',
        'daily_withdrawal_limit_minor',
        'monthly_withdrawal_limit_minor',
        'manual_approval_required',
        'allowed_payout_methods',
        'qualified_watch_seconds',
        'max_qualified_plays_per_day',
        'creator_upload_settings',
        'partner_withdrawal_fee_bps',
        'creator_withdrawal_fee_bps',
        'partner_min_withdrawal_minor',
        'creator_min_withdrawal_minor',
        'partner_max_withdrawal_minor',
        'creator_max_withdrawal_minor',
        'partner_withdrawals_enabled',
        'creator_withdrawals_enabled',
        'withdrawal_cooldown_minutes',
        'maximum_pending_withdrawals',
        'partner_commission_scope',
        'partner_first_payment_from',
        'partner_inactive_after_days',
        'partner_inactive_rate_bps',
    ];

    protected function casts(): array
    {
        return [
            'commission_rate' => 'decimal:2',
            'min_withdrawal_amount' => 'decimal:2',
            'auto_payout_enabled' => 'boolean',
            'manual_payout_enabled' => 'boolean',
            'unverified_creator_earns' => 'boolean',
            'earnings_pending_until_approval' => 'boolean',
            'iotec_disbursement_enabled' => 'boolean',
            'pawapay_disbursement_enabled' => 'boolean',
            'manual_approval_required' => 'boolean',
            'allowed_payout_methods' => 'array',
            'creator_upload_settings' => 'array',
            'partner_withdrawals_enabled' => 'boolean',
            'creator_withdrawals_enabled' => 'boolean',
            'partner_withdrawal_fee_bps' => 'integer',
            'creator_withdrawal_fee_bps' => 'integer',
            'partner_min_withdrawal_minor' => 'integer',
            'creator_min_withdrawal_minor' => 'integer',
            'partner_max_withdrawal_minor' => 'integer',
            'creator_max_withdrawal_minor' => 'integer',
            'withdrawal_cooldown_minutes' => 'integer',
            'maximum_pending_withdrawals' => 'integer',
            'partner_first_payment_from' => 'datetime',
            'partner_inactive_after_days' => 'integer',
            'partner_inactive_rate_bps' => 'integer',
        ];
    }

    public function withdrawalFeeBps(string $beneficiaryType): int
    {
        return max(0, min(10000, (int) ($beneficiaryType === 'partner'
            ? ($this->partner_withdrawal_fee_bps ?? 1000)
            : ($this->creator_withdrawal_fee_bps ?? 1000))));
    }

    public function withdrawalMinimumMinor(string $beneficiaryType): int
    {
        $fallback = (int) ($this->min_withdrawal_minor ?? \App\Services\MoneyService::toMinor((string) $this->min_withdrawal_amount));

        return max(0, (int) ($beneficiaryType === 'partner'
            ? ($this->partner_min_withdrawal_minor ?? $fallback)
            : ($this->creator_min_withdrawal_minor ?? $fallback)));
    }

    public function withdrawalMaximumMinor(string $beneficiaryType): ?int
    {
        $value = $beneficiaryType === 'partner'
            ? $this->partner_max_withdrawal_minor
            : $this->creator_max_withdrawal_minor;

        return $value !== null ? max(0, (int) $value) : null;
    }

    public function withdrawalsEnabledFor(string $beneficiaryType): bool
    {
        return (bool) ($beneficiaryType === 'partner'
            ? ($this->partner_withdrawals_enabled ?? true)
            : ($this->creator_withdrawals_enabled ?? true));
    }

    /**
     * Get the current financial settings (singleton row).
     */
    public static function current(): ?self
    {
        return static::first();
    }

    protected static function booted(): void
    {
        static::saving(function (FinancialSetting $settings): void {
            $creatorShare = (int) ($settings->creator_share_bps ?? 7000);
            $platformShare = (int) ($settings->platform_share_bps ?? 3000);
            if ($creatorShare + $platformShare !== 10000) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'creator_share_bps' => ['Creator and platform shares must add up to exactly 100%.'],
                ]);
            }

            if ($settings->auto_payout_enabled) {
                $hasAutomaticRail = CreatorPayoutOption::query()
                    ->where('automation_type', 'automatic')
                    ->where('is_enabled', true)
                    ->where('is_configured', true)
                    ->exists();
                if (! $hasAutomaticRail) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'auto_payout_enabled' => ['Enable and configure an automatic payout provider before turning on automatic payouts.'],
                    ]);
                }
            }
        });
    }
}
