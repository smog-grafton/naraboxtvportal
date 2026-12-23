<?php

namespace Database\Seeders;

use App\Models\CreatorPlan;
use App\Models\CreatorProcessingProfile;
use Illuminate\Database\Seeder;

class CreatorPlanSeeder extends Seeder
{
    public function run(): void
    {
        $compact = CreatorProcessingProfile::query()->where('slug', '720-compact')->firstOrFail();

        foreach ([
            [
                'name' => 'Revenue Share',
                'slug' => 'revenue-share',
                'monthly_price_minor' => 0,
                'creator_share_bps' => 7000,
                'narabox_share_bps' => 3000,
                'processing_priority' => 'standard',
                'default_processing_profile_id' => $compact->id,
                'active_title_limit' => null,
                'concurrent_processing_limit' => 1,
                'storage_allowance_bytes' => null,
                'advanced_analytics' => false,
                'campaign_tools' => false,
                'enhanced_processing_eligibility' => false,
                'managed_assistance_eligibility' => true,
                'is_active' => true,
                'metadata' => ['currency' => 'UGX'],
            ],
            [
                'name' => 'Creator Pro',
                'slug' => 'creator-pro',
                'monthly_price_minor' => 40000,
                'creator_share_bps' => 8500,
                'narabox_share_bps' => 1500,
                'processing_priority' => 'high',
                'default_processing_profile_id' => $compact->id,
                'active_title_limit' => null,
                'concurrent_processing_limit' => 2,
                'storage_allowance_bytes' => null,
                'advanced_analytics' => true,
                'campaign_tools' => true,
                'enhanced_processing_eligibility' => true,
                'managed_assistance_eligibility' => true,
                'is_active' => true,
                'metadata' => ['currency' => 'UGX'],
            ],
        ] as $plan) {
            CreatorPlan::updateOrCreate(['slug' => $plan['slug']], $plan);
        }
    }
}
