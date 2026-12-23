<?php

namespace Database\Seeders;

use App\Models\PartnerBenefitType;
use Illuminate\Database\Seeder;

class PartnerBenefitTypeSeeder extends Seeder
{
    public function run(): void
    {
        $firstMovie = PartnerBenefitType::query()->firstOrNew(['code' => PartnerBenefitType::FIRST_MOVIE_FREE]);
        $firstMovie->fill([
            'name' => 'First Movie Free',
            'description' => 'Allows an attributed viewer to claim one paid movie for playback without creating revenue or commission.',
            'default_configuration' => [
                'eligible_content_types' => ['MOVIE'],
                'funding_rule' => 'platform_promotion_unallocated',
            ],
        ]);
        if (! $firstMovie->exists) {
            $firstMovie->globally_enabled = false;
        }
        $firstMovie->save();

        $firstPayment = PartnerBenefitType::query()->firstOrNew(['code' => PartnerBenefitType::FIRST_PAYMENT_DISCOUNT]);
        $firstPayment->fill([
            'name' => 'First Payment Discount',
            'description' => 'Discounts the first settled movie or subscription payment. Accounting uses the actual amount collected.',
            'default_configuration' => [
                'percentage_bps' => 1000,
                'maximum_discount_minor' => 0,
                'minimum_spend_minor' => 0,
                'minimum_payable_minor' => 500,
                'eligible_transaction_types' => ['RENT', 'BUY', 'SUBSCRIPTION'],
            ],
        ]);
        if (! $firstPayment->exists) {
            $firstPayment->globally_enabled = false;
        }
        $firstPayment->save();
    }
}
