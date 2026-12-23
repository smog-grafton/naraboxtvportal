<?php

namespace Database\Seeders;

use App\Models\CreatorProcessingProfile;
use Illuminate\Database\Seeder;

class CreatorProcessingProfileSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            [
                'name' => '720 Compact',
                'slug' => '720-compact',
                'maximum_resolution' => 720,
                'fast_start' => true,
                'hls_enabled' => false,
                'enhanced_streaming' => false,
                // These are the exact keys accepted by Teletyde's
                // normalize_processing_options(), not a parallel encoder DSL.
                'encoder_options' => [
                    'mode' => '720p_compact',
                    'rf' => 26,
                    'max_frame_rate' => 30,
                    'fast_start' => true,
                    'encoder_preset' => 'veryfast',
                    'require_compatible' => true,
                ],
                'is_creator_default' => true,
                'is_active' => true,
            ],
            [
                'name' => '1080 Optimized',
                'slug' => '1080-optimized',
                'maximum_resolution' => 1080,
                'fast_start' => true,
                'hls_enabled' => false,
                'enhanced_streaming' => false,
                'encoder_options' => [
                    'mode' => '1080p_balanced',
                    'rf' => 23,
                    'max_frame_rate' => 30,
                    'fast_start' => true,
                    'encoder_preset' => 'veryfast',
                    'require_compatible' => true,
                ],
                'is_creator_default' => false,
                'is_active' => true,
            ],
            [
                'name' => '720p HLS',
                'slug' => '720-hls',
                'maximum_resolution' => 720,
                'fast_start' => true,
                'hls_enabled' => true,
                'enhanced_streaming' => true,
                // The compact MP4 transform is real today. The HLS delivery
                // flag is deliberately gated by the program setting until a
                // Teletyde HLS delivery worker is enabled in production.
                'encoder_options' => [
                    'mode' => '720p_compact',
                    'rf' => 26,
                    'max_frame_rate' => 30,
                    'fast_start' => true,
                    'encoder_preset' => 'veryfast',
                    'require_compatible' => true,
                ],
                'is_creator_default' => false,
                'is_active' => true,
            ],
            [
                'name' => 'Adaptive HLS',
                'slug' => 'adaptive-hls',
                'maximum_resolution' => 1080,
                'fast_start' => true,
                'hls_enabled' => true,
                'enhanced_streaming' => true,
                'encoder_options' => [
                    'mode' => '1080p_balanced',
                    'rf' => 23,
                    'max_frame_rate' => 30,
                    'fast_start' => true,
                    'encoder_preset' => 'veryfast',
                    'require_compatible' => true,
                ],
                'is_creator_default' => false,
                'is_active' => true,
            ],
        ] as $profile) {
            CreatorProcessingProfile::updateOrCreate(['slug' => $profile['slug']], $profile);
        }
    }
}
