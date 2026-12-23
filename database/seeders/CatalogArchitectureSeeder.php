<?php

namespace Database\Seeders;

use App\Models\CatalogCollection;
use App\Models\CatalogPlatformPolicy;
use App\Models\Category;
use App\Models\Country;
use Illuminate\Database\Seeder;

class CatalogArchitectureSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['code' => 'UG', 'name' => 'Uganda', 'region' => 'East Africa'],
            ['code' => 'KE', 'name' => 'Kenya', 'region' => 'East Africa'],
            ['code' => 'TZ', 'name' => 'Tanzania', 'region' => 'East Africa'],
            ['code' => 'RW', 'name' => 'Rwanda', 'region' => 'East Africa'],
            ['code' => 'BI', 'name' => 'Burundi', 'region' => 'East Africa'],
            ['code' => 'CD', 'name' => 'Democratic Republic of the Congo', 'region' => 'Central Africa'],
        ] as $country) {
            Country::updateOrCreate(['code' => $country['code']], $country + ['is_active' => true]);
        }

        foreach ([
            ['name' => 'Ugandan Movies', 'slug' => 'ugandan-movies', 'description' => 'Feature films originating from Uganda'],
            ['name' => 'Ugandan Series', 'slug' => 'ugandan-series', 'description' => 'Series originating from Uganda'],
        ] as $category) {
            Category::updateOrCreate(['slug' => $category['slug']], $category);
        }

        foreach ([
            ['name' => 'Ugandan Movies', 'slug' => 'ugandan-movies', 'description' => 'Local Ugandan feature films', 'sort_order' => 10],
            ['name' => 'Ugandan Series', 'slug' => 'ugandan-series', 'description' => 'Local Ugandan television and web series', 'sort_order' => 20],
            ['name' => 'Ugawood', 'slug' => 'ugawood', 'description' => 'Cinema made in Uganda', 'sort_order' => 30],
            ['name' => 'Wakaliwood', 'slug' => 'wakaliwood', 'description' => 'Ugandan action and independent cinema', 'sort_order' => 40],
            ['name' => 'Local Productions', 'slug' => 'local-productions', 'description' => 'NaraBox local production partners', 'sort_order' => 50],
        ] as $collection) {
            CatalogCollection::updateOrCreate(['slug' => $collection['slug']], $collection + [
                'is_active' => true,
                'platform_visibility' => ['web', 'android_mobile', 'android_tv', 'ios'],
            ]);
        }

        CatalogPlatformPolicy::updateOrCreate(
            ['platform' => 'ios'],
            [
                'mode' => CatalogPlatformPolicy::MODE_FULL,
                'allowed_country_codes' => ['UG'],
                'requires_explicit_eligibility' => true,
            ],
        );
    }
}
