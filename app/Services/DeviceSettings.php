<?php

namespace App\Services;

use App\Models\SecuritySetting;

class DeviceSettings
{
    public const DEFAULTS = [
        'pairing_enabled' => true,
        'scanner_enabled' => true,
        'web_pairing_enabled' => true,
        'sharing_enabled' => false,
        'device_management_enabled' => true,
        'manual_codes_enabled' => true,
        'show_onboarding' => true,
        'enforce_device_limits' => false,
        'enforce_stream_limits' => false,
        'default_free_account_device_limit' => 2,
        'default_free_account_stream_limit' => 1,
        'pairing_expiry_minutes' => 5,
        'stream_ttl_seconds' => 120,
    ];

    public function all(): array
    {
        $stored = SecuritySetting::where('key', 'like', 'devices.%')->get()->mapWithKeys(
            fn ($row) => [substr($row->key, 8) => $row->value['value'] ?? null]
        )->all();

        return array_replace(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    public function save(array $values, ?int $adminId = null): void
    {
        foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
            SecuritySetting::updateOrCreate(['key' => 'devices.'.$key], [
                'value' => ['value' => is_bool(self::DEFAULTS[$key]) ? (bool) $value : (int) $value],
                'updated_by' => $adminId,
            ]);
        }
    }
}
