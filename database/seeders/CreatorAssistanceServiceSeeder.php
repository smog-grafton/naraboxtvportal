<?php

namespace Database\Seeders;

use App\Models\CreatorAssistanceService;
use Illuminate\Database\Seeder;

class CreatorAssistanceServiceSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            [
                'name' => 'Movie Import Assistance',
                'slug' => 'movie-import-assistance',
                'fee_minor' => 5000,
                'is_enabled' => true,
                'description' => 'NaraBox imports and prepares one movie source supplied by the creator.',
            ],
            [
                'name' => 'TV Season Import Assistance',
                'slug' => 'tv-season-import-assistance',
                'fee_minor' => 10000,
                'is_enabled' => true,
                'description' => 'NaraBox imports a supplied TV season and helps prepare its episode sources.',
            ],
            [
                'name' => 'Manual Metadata Assistance',
                'slug' => 'manual-metadata-assistance',
                'fee_minor' => 3000,
                'is_enabled' => true,
                'description' => 'NaraBox helps complete title, artwork and catalog metadata before review.',
            ],
        ] as $service) {
            CreatorAssistanceService::updateOrCreate(['slug' => $service['slug']], $service);
        }
    }
}
