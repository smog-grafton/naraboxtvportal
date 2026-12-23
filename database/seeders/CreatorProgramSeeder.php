<?php

namespace Database\Seeders;

use App\Models\FinancialSetting;
use Illuminate\Database\Seeder;

class CreatorProgramSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            CreatorProcessingProfileSeeder::class,
            CreatorPlanSeeder::class,
            CreatorProcessingAddonSeeder::class,
            CreatorAssistanceServiceSeeder::class,
            CreatorSettingsSeeder::class,
        ]);

        // Keep the established settlement engine's legacy fallback aligned
        // with the program settings. The program service remains authoritative
        // once the new settings table is present.
        FinancialSetting::current()?->update([
            'subscription_pool_bps' => 5000,
            'creator_share_bps' => 7000,
            'platform_share_bps' => 3000,
        ]);

        $this->command?->info('Creator Program plans, processing profiles, add-ons, assistance services and settings are ready.');
    }
}
