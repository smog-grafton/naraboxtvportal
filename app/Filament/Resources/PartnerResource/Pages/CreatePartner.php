<?php

namespace App\Filament\Resources\PartnerResource\Pages;

use App\Filament\Resources\PartnerResource;
use App\Models\PartnerBenefit;
use App\Models\PartnerBenefitType;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreatePartner extends CreateRecord
{
    protected static string $resource = PartnerResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['slug'] = Str::slug($data['slug'] ?? $data['display_name']);
        $data['referral_code'] = strtoupper(trim((string) ($data['referral_code'] ?? Str::upper(Str::slug($data['slug'], '')))));
        $data += [
            'default_commission_bps' => 2000,
            'attribution_window_days' => 30,
            'commission_duration_days' => 180,
            'payout_hold_days' => 7,
            'minimum_payout_minor' => 10000,
        ];

        return $data;
    }

    protected function afterCreate(): void
    {
        PartnerBenefitType::query()->each(function (PartnerBenefitType $type): void {
            PartnerBenefit::query()->firstOrCreate(
                [
                    'partner_id' => $this->record->id,
                    'benefit_type_id' => $type->id,
                ],
                [
                    'enabled' => false,
                    'configuration' => $type->default_configuration,
                ]
            );
        });
    }
}
