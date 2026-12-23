<?php

namespace App\Services;

use App\Models\CreatorPayoutMethod;
use App\Models\FinancialSetting;

final class WithdrawalPolicyService
{
    public function settings(): FinancialSetting
    {
        return FinancialSetting::current() ?? new FinancialSetting([
            'currency' => 'UGX',
            'partner_withdrawal_fee_bps' => 1000,
            'creator_withdrawal_fee_bps' => 1000,
            'partner_min_withdrawal_minor' => 10000,
            'creator_min_withdrawal_minor' => 10000,
            'partner_withdrawals_enabled' => true,
            'creator_withdrawals_enabled' => true,
            'maximum_pending_withdrawals' => 1,
        ]);
    }

    public function calculate(int $grossMinor, string $beneficiaryType): array
    {
        $settings = $this->settings();
        $feeRateBps = $settings->withdrawalFeeBps($beneficiaryType);
        $feeMinor = MoneyService::share($grossMinor, $feeRateBps);

        return [
            'fee_type' => 'percentage',
            'fee_rate_bps' => $feeRateBps,
            'fee_amount_minor' => $feeMinor,
            'net_amount_minor' => max(0, $grossMinor - $feeMinor),
        ];
    }

    public function snapshot(CreatorPayoutMethod $method, string $currency = 'UGX'): array
    {
        $phone = $method->method_type === 'mobile_money'
            ? $method->destination('phone_number')
            : null;

        return [
            'method_type' => $method->method_type,
            'provider' => $method->provider,
            'phone_number' => $phone ? IoTeCService::normalizePhone($phone) : null,
            'account_name' => $method->destination('account_name'),
            'account_number' => $method->destination('account_number'),
            'bank_name' => $method->bank_name,
            'bank_code' => $method->bank_code,
            'country' => 'UG',
            'currency' => strtoupper($currency),
        ];
    }

    public function publicPolicy(string $beneficiaryType): array
    {
        $settings = $this->settings();
        $feeRateBps = $settings->withdrawalFeeBps($beneficiaryType);

        return [
            'enabled' => $settings->withdrawalsEnabledFor($beneficiaryType),
            'fee_type' => 'percentage',
            'fee_rate_bps' => $feeRateBps,
            'fee_rate_percent' => $feeRateBps / 100,
            'minimum_minor' => $settings->withdrawalMinimumMinor($beneficiaryType),
            'maximum_minor' => $settings->withdrawalMaximumMinor($beneficiaryType),
            'currency' => $settings->currency ?: 'UGX',
            'maximum_pending_withdrawals' => max(1, (int) ($settings->maximum_pending_withdrawals ?? 1)),
        ];
    }
}
