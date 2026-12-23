<?php

namespace Database\Seeders;

use App\Models\CreatorProcessingAddon;
use App\Models\CreatorProcessingProfile;
use Illuminate\Database\Seeder;

class CreatorProcessingAddonSeeder extends Seeder
{
    public function run(): void
    {
        $profileIds = CreatorProcessingProfile::query()->pluck('id', 'slug');

        foreach ([
            [
                'name' => '720p HLS',
                'slug' => '720p-hls',
                'description' => '720p compact delivery with HLS playback packaging.',
                'price_minor' => 3000,
                'processing_profile_id' => $profileIds['720-hls'] ?? null,
                'storage_multiplier' => 1.40,
                // Teletyde currently delivers the compact MP4 only. Keeping
                // the paid HLS product disabled prevents selling a rendition
                // that the worker cannot yet create.
                'is_enabled' => false,
                'metadata' => ['delivery' => 'hls', 'requires_hls_worker' => true],
            ],
            [
                'name' => '1080p Optimized',
                'slug' => '1080p-optimized',
                'description' => 'High-definition optimized MP4 for Creator Pro titles.',
                'price_minor' => 5000,
                'processing_profile_id' => $profileIds['1080-optimized'] ?? null,
                'storage_multiplier' => 1.80,
                'is_enabled' => true,
                'metadata' => ['delivery' => 'mp4', 'requires_creator_pro' => true],
            ],
            [
                'name' => 'Adaptive HLS',
                'slug' => 'adaptive-hls',
                'description' => 'Adaptive HLS packaging for eligible Creator Pro titles.',
                'price_minor' => 8000,
                'processing_profile_id' => $profileIds['adaptive-hls'] ?? null,
                'storage_multiplier' => 2.20,
                'is_enabled' => false,
                'metadata' => ['delivery' => 'adaptive_hls', 'requires_hls_worker' => true, 'requires_creator_pro' => true],
            ],
        ] as $addon) {
            CreatorProcessingAddon::updateOrCreate(['slug' => $addon['slug']], $addon);
        }
    }
}
