<?php

namespace Database\Seeders;

use App\Models\FinancialSetting;
use Illuminate\Database\Seeder;

class WithdrawalSettingsSeeder extends Seeder
{
    public function run(): void
    {
        $settings = FinancialSetting::first() ?? new FinancialSetting;
        $defaults = [
            'currency' => 'UGX',
            'partner_withdrawal_fee_bps' => 1000,
            'creator_withdrawal_fee_bps' => 1000,
            'partner_min_withdrawal_minor' => 10000,
            'creator_min_withdrawal_minor' => 10000,
            'partner_withdrawals_enabled' => true,
            'creator_withdrawals_enabled' => true,
            'manual_approval_required' => true,
            'maximum_pending_withdrawals' => 1,
            'withdrawal_cooldown_minutes' => 0,
        ];

        foreach ($defaults as $key => $value) {
            if ($settings->getAttribute($key) === null) {
                $settings->setAttribute($key, $value);
            }
        }
        $settings->save();
    }
}
