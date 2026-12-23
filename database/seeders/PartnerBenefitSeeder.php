<?php

namespace Database\Seeders;

use App\Models\Partner;
use App\Models\PartnerBenefit;
use App\Models\PartnerBenefitType;
use Illuminate\Database\Seeder;

class PartnerBenefitSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(PartnerBenefitTypeSeeder::class);

        Partner::query()->select('id')->chunkById(200, function ($partners): void {
            $types = PartnerBenefitType::query()->get();
            foreach ($partners as $partner) {
                foreach ($types as $type) {
                    PartnerBenefit::query()->firstOrCreate(
                        [
                            'partner_id' => $partner->id,
                            'benefit_type_id' => $type->id,
                        ],
                        [
                            'enabled' => false,
                            'configuration' => $type->default_configuration,
                        ]
                    );
                }
            }
        });
    }
}
