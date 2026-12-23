<?php

namespace Database\Seeders;

use App\Models\SecuritySetting;
use App\Services\DeviceSettings;
use Illuminate\Database\Seeder;

class DeviceSettingsSeeder extends Seeder
{
    public function run(): void
    {
        foreach (DeviceSettings::DEFAULTS as $key => $value) {
            SecuritySetting::firstOrCreate(['key' => 'devices.'.$key], [
                'value' => ['value' => $value],
                'description' => 'Devices and pairing: '.str_replace('_', ' ', $key),
            ]);
        }
    }
}
