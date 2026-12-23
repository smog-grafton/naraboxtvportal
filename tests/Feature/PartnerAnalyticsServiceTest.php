<?php

namespace Tests\Feature;

use App\Models\Partner;
use App\Models\PartnerAttribution;
use App\Models\PartnerEarning;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\PartnerAnalyticsService;
use App\Services\PartnerWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PartnerAnalyticsServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_unique_paying_viewer_is_not_confused_with_transaction_count(): void
    {
        $partnerUser = User::factory()->create();
        $partner = Partner::query()->create([
            'user_id' => $partnerUser->id,
            'display_name' => 'MovieChamp',
            'slug' => 'moviechamp-5926',
            'referral_code' => 'MOVIECHAMP',
            'status' => 'active',
            'default_commission_bps' => 2800,
        ]);
        $viewers = User::factory()->count(228)->create();
        foreach ($viewers as $viewer) {
            PartnerAttribution::query()->create([
                'user_id' => $viewer->id,
                'partner_id' => $partner->id,
                'attribution_method' => 'referral_code',
                'referral_code' => $partner->referral_code,
                'attributed_at' => now(),
                'commission_valid_from' => now(),
                'commission_valid_until' => now()->addMonth(),
                'locked_at' => now(),
            ]);
        }

        $gateway = PaymentGateway::query()->create([
            'name' => 'Test Gateway', 'slug' => 'analytics-test', 'code' => 'ANALYTICS',
            'type' => 'AUTOMATIC', 'display_name' => 'Analytics Test', 'is_active' => true,
        ]);
        $payer = $viewers->first();
        foreach (range(1, 23) as $number) {
            $amount = $number === 23 ? 3500 : 2500;
            $transaction = PaymentTransaction::query()->create([
                'user_id' => $payer->id,
                'payment_gateway_id' => $gateway->id,
                'type' => 'SUBSCRIPTION',
                'transaction_ref' => 'ANALYTICS-'.$number,
                'amount' => $amount,
                'status' => 'SUCCESS',
            ]);
            $earning = PartnerEarning::query()->create([
                'partner_id' => $partner->id,
                'user_id' => $partnerUser->id,
                'viewer_user_id' => $payer->id,
                'transaction_id' => $transaction->id,
                'gross_amount' => $amount,
                'commissionable_amount' => $amount,
                'partner_rate' => 28,
                'partner_amount' => $number === 23 ? 980 : 700,
                'gross_amount_minor' => $amount,
                'commissionable_amount_minor' => $amount,
                'partner_rate_bps' => 2800,
                'partner_amount_minor' => $number === 23 ? 980 : 700,
                'status' => 'pending',
                'idempotency_key' => 'analytics-earning-'.$number,
                'earned_at' => now(),
                'available_at' => now()->addDays(7),
            ]);
            app(PartnerWalletService::class)->postCommission($partnerUser, $earning);
        }

        $metrics = app(PartnerAnalyticsService::class)->summary($partner);

        $this->assertSame(228, $metrics['registrations']);
        $this->assertSame(1, $metrics['paying_viewers']);
        $this->assertSame(23, $metrics['successful_transactions']);
        $this->assertSame(0.44, $metrics['payment_conversion_rate']);
        $this->assertSame(58500, $metrics['net_commissionable_revenue_minor']);
        $this->assertSame(16380, $metrics['commission_earned_minor']);
        $this->assertSame(16380, $metrics['pending_commission_minor']);
    }
}
