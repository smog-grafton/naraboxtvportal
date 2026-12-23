<?php

namespace Database\Seeders;

use App\Models\CreatorProgramSetting;
use Illuminate\Database\Seeder;

class CreatorSettingsSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['key' => 'default_creator_profile', 'label' => 'Default Creator Profile', 'value' => '720-compact', 'group_name' => 'processing', 'description' => 'Default profile for free Creator Program source submissions.'],
            ['key' => 'maximum_creator_resolution', 'label' => 'Maximum Creator Resolution', 'value' => 720, 'group_name' => 'processing', 'description' => 'Maximum source optimization height for the default creator flow.'],
            ['key' => 'creator_fast_start', 'label' => 'Creator Fast Start', 'value' => true, 'group_name' => 'processing', 'description' => 'Move MP4 metadata for faster progressive playback.'],
            ['key' => 'creator_hls_availability', 'label' => 'Creator HLS Availability', 'value' => false, 'group_name' => 'processing', 'description' => 'Only enable after Teletyde HLS delivery is deployed.'],
            ['key' => 'creator_1080p_availability', 'label' => 'Creator 1080p Availability', 'value' => false, 'group_name' => 'processing', 'description' => 'Controls whether eligible paid 1080p processing can be requested.'],
            ['key' => 'maximum_source_size_bytes', 'label' => 'Maximum Source Size', 'value' => 21474836480, 'group_name' => 'processing', 'description' => 'Maximum original source size accepted before Teletyde downloads Telegram bytes.'],
            ['key' => 'concurrent_jobs_per_creator', 'label' => 'Concurrent Jobs per Creator', 'value' => 1, 'group_name' => 'processing', 'description' => 'Default concurrent Creator Program processing limit.'],
            ['key' => 'revenue_share_priority', 'label' => 'Revenue Share Priority', 'value' => 'standard', 'group_name' => 'processing', 'description' => 'Queue priority for Revenue Share creators.'],
            ['key' => 'creator_pro_priority', 'label' => 'Creator Pro Priority', 'value' => 'high', 'group_name' => 'processing', 'description' => 'Queue priority for Creator Pro creators.'],
            ['key' => 'managed_creator_priority', 'label' => 'Managed Creator Priority', 'value' => 'high', 'group_name' => 'processing', 'description' => 'Queue priority for assistance requests handled by NaraBox.'],
            ['key' => 'retry_limit', 'label' => 'Retry Limit', 'value' => 3, 'group_name' => 'processing', 'description' => 'Maximum automatic creator source retries before manual review.'],
            ['key' => 'polling_interval_seconds', 'label' => 'Polling / Reconciliation Interval', 'value' => 15, 'group_name' => 'processing', 'description' => 'Portal refresh and reconciliation interval for active jobs.'],
            ['key' => 'creator_movie_min_purchase', 'label' => 'Creator Movie Minimum Purchase', 'value' => 500, 'group_name' => 'monetization', 'description' => 'Minimum sale price a creator may set, in UGX.'],
            ['key' => 'creator_movie_max_purchase', 'label' => 'Creator Movie Maximum Purchase', 'value' => 3000, 'group_name' => 'monetization', 'description' => 'Maximum sale price a creator may set, in UGX.'],
            ['key' => 'creator_movie_min_rental', 'label' => 'Creator Movie Minimum Rental', 'value' => 300, 'group_name' => 'monetization', 'description' => 'Minimum rental price a creator may set, in UGX.'],
            ['key' => 'creator_movie_max_rental', 'label' => 'Creator Movie Maximum Rental', 'value' => 1500, 'group_name' => 'monetization', 'description' => 'Maximum rental price a creator may set, in UGX.'],
            ['key' => 'creator_subscription_pool_bps', 'label' => 'Creator Subscription Pool', 'value' => 5000, 'group_name' => 'finance', 'description' => 'Creator portion of qualifying subscription revenue in basis points.'],
            ['key' => 'narabox_subscription_retained_bps', 'label' => 'NaraBox Subscription Retained', 'value' => 5000, 'group_name' => 'finance', 'description' => 'NaraBox retained portion of qualifying subscription revenue in basis points.'],
        ] as $setting) {
            CreatorProgramSetting::updateOrCreate(['key' => $setting['key']], $setting);
        }
    }
}
