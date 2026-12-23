<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogPlatformPolicy extends Model
{
    public const MODE_FULL = 'full';

    public const MODE_RESTRICTED_LOCAL = 'restricted_local';

    protected $fillable = ['platform', 'mode', 'allowed_country_codes', 'requires_explicit_eligibility', 'restrict_to_uganda', 'version'];

    public function restrictionEnabled(): bool
    {
        return $this->restrict_to_uganda ?? ($this->mode === self::MODE_RESTRICTED_LOCAL || $this->requires_explicit_eligibility);
    }

    protected function casts(): array
    {
        return [
            'allowed_country_codes' => 'array',
            'requires_explicit_eligibility' => 'boolean',
            'version' => 'integer',
            'restrict_to_uganda' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $policy): void {
            if ($policy->isDirty(['mode', 'allowed_country_codes', 'requires_explicit_eligibility', 'restrict_to_uganda'])) {
                $policy->version = (int) $policy->getOriginal('version') + 1;
            }
        });
    }
}
