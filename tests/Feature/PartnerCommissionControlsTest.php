<?php

namespace Tests\Feature;

use App\Filament\Resources\PartnerResource\Pages\ViewPartner;
use App\Models\FinancialSetting;
use App\Models\Partner;
use App\Models\PartnerAttribution;
use App\Models\PartnerCampaign;
use App\Models\PartnerCommissionOverride;
use App\Models\PartnerEarning;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Role;
use App\Models\User;
use App\Services\PartnerActivityService;
use App\Services\PartnerAdministrationService;
use App\Services\PartnerAttributionService;
use App\Services\PartnerCommissionPolicy;
use App\Services\PartnerTransactionAssignmentService;
use App\Services\PartnerWalletService;
use App\Services\RevenueAllocationService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class PartnerCommissionControlsTest extends TestCase
{
    use RefreshDatabase;

    private Partner $partner;

    private User $admin;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(
            ['name' => 'admin'], ['display_name' => 'Administrator', 'description' => 'Administrator']
        )->id]);
        $this->partner = Partner::query()->create([
            'user_id' => User::factory()->create()->id,
            'display_name' => 'Open Partner',
            'slug' => 'open-partner',
            'referral_code' => 'OPENPARTNER',
            'status' => 'active',
            'default_commission_bps' => 2000,
            'commission_duration_days' => 180,
            'payout_hold_days' => 0,
            'agreement_start_at' => now()->subYear(),
        ]);
        $this->viewer = $this->referredViewer();
    }

    public function test_only_the_first_payment_of_a_viewer_pays_the_partner(): void
    {
        $first = $this->pay($this->viewer, 10000);
        $renewal = $this->pay($this->viewer, 10000);
        $rental = $this->pay($this->viewer, 5000, 'RENT');

        $this->assertSame(2000, $first['partner_earning']->partner_amount_minor);
        $this->assertNull($renewal['partner_earning']);
        $this->assertSame(10000, $renewal['allocation']['platform_final_minor']);
        $this->assertSame('repeat_payment_not_commissionable', $renewal['allocation']['partner_rate_source']);
        $this->assertNull($rental['partner_earning']);
        $this->assertDatabaseCount('partner_earnings', 1);
    }

    public function test_running_the_first_payment_again_does_not_pay_twice(): void
    {
        $first = $this->pay($this->viewer, 10000);
        $again = app(RevenueAllocationService::class)->allocateFromTransaction(
            PaymentTransaction::findOrFail($first['partner_earning']->transaction_id)
        );

        $this->assertSame($first['partner_earning']->id, $again['partner_earning']->id);
        $this->assertDatabaseCount('partner_earnings', 1);
    }

    public function test_an_older_payment_confirmed_late_does_not_pay_a_second_commission(): void
    {
        $slow = $this->transaction($this->viewer, 10000, 'SUBSCRIPTION', 'PENDING');
        $this->travel(5)->minutes();
        $this->assertNotNull($this->pay($this->viewer, 10000)['partner_earning']);

        $slow->update(['status' => 'SUCCESS']);
        $late = app(RevenueAllocationService::class)->allocateFromTransaction($slow);

        $this->assertNull($late['partner_earning']);
        $this->assertDatabaseCount('partner_earnings', 1);
    }

    public function test_a_free_payment_does_not_use_up_the_first_payment(): void
    {
        $this->pay($this->viewer, 0);

        $this->assertSame(2000, $this->pay($this->viewer, 10000)['partner_earning']->partner_amount_minor);
    }

    public function test_payments_from_before_the_rule_and_exempt_partners_keep_every_payment(): void
    {
        $this->settings(['partner_first_payment_from' => now()->addDay()]);
        $this->pay($this->viewer, 10000);
        $this->assertNotNull($this->pay($this->viewer, 10000)['partner_earning']);

        $this->travel(2)->days();
        $this->assertNull($this->pay($this->viewer, 10000)['partner_earning']);

        app(PartnerAdministrationService::class)->setCommissionScope(
            $this->partner, $this->admin, PartnerCommissionPolicy::ALL_PAYMENTS, 'Runs our radio campaign'
        );
        $this->assertNotNull($this->pay($this->viewer, 10000)['partner_earning']);
    }

    public function test_ending_a_boost_returns_the_partner_to_the_standard_rate(): void
    {
        $admin = app(PartnerAdministrationService::class);
        $boost = $admin->createCommissionOverride(
            $this->partner, $this->admin, 4000, now()->subHour(), now()->addMonth(), 'Extended launch boost'
        );
        $duringBoost = $this->transaction($this->viewer, 10000, 'SUBSCRIPTION', 'PENDING');
        $this->assertSame(4000, $this->partner->rateFor('SUBSCRIPTION'));

        $this->travel(1)->minutes();
        $admin->endCommissionOverride($boost, $this->admin, 'Campaign is over');

        $this->assertSame(2000, $this->partner->rateFor('SUBSCRIPTION'));
        $this->assertDatabaseHas('creator_audit_logs', ['event' => 'partner.commission_override_ended']);

        // Started while the boost ran, so it keeps the boosted rate.
        $duringBoost->update(['status' => 'SUCCESS']);
        $this->assertSame(4000, app(RevenueAllocationService::class)
            ->allocateFromTransaction($duringBoost)['partner_earning']->partner_amount_minor);
    }

    public function test_a_lower_rate_replaces_a_boost_until_it_is_ended(): void
    {
        $admin = app(PartnerAdministrationService::class);
        $boost = $admin->createCommissionOverride(
            $this->partner, $this->admin, 4000, now()->subHour(), now()->addMonth(), 'Launch boost'
        );

        $this->travel(1)->seconds();
        $lower = $admin->createCommissionOverride(
            $this->partner, $this->admin, 500, now(), null, 'Fake sign-ups from one address', null, null, true
        );

        $this->assertSame('ended', $boost->refresh()->state());
        $this->assertSame(PartnerCommissionOverride::REDUCTION, $lower->kind);
        $this->assertSame(500, $this->partner->rateFor('RENT', null, now()->addYear()));

        $this->travel(1)->seconds();
        $admin->endCommissionOverride($lower, $this->admin, 'Cleared');
        $this->assertSame(2000, $this->partner->rateFor('RENT'));
    }

    public function test_the_partner_portal_shows_the_rate_that_payments_use(): void
    {
        app(PartnerAdministrationService::class)->createCommissionOverride(
            $this->partner, $this->admin, 500, now()->subMinute(), null,
            'Internal: click fraud suspected', null, 'Your sign-ups are being checked.', true
        );
        Sanctum::actingAs($this->partner->user);

        $commission = $this->getJson('/api/v1/partner/dashboard', $this->apiHeaders())
            ->assertOk()->assertDontSee('click fraud suspected')->json('data.commission');
        $paid = $this->pay($this->viewer, 10000)['partner_earning'];

        $this->assertSame(500, $commission['rate_bps']);
        $this->assertSame(2000, $commission['standard_rate_bps']);
        $this->assertSame('Your sign-ups are being checked.', $commission['change']['note']);
        $this->assertSame('first_payment', $commission['scope']);
        $this->assertSame($commission['rate_bps'], $paid->partner_rate_bps);
        $this->assertSame(500, $paid->partner_amount_minor);
    }

    public function test_a_partner_cannot_set_the_rate_of_a_campaign(): void
    {
        Sanctum::actingAs($this->partner->user);
        $created = $this->postJson('/api/v1/partner/campaigns', [
            'name' => 'My own rate', 'commission_bps' => 10000,
        ], $this->apiHeaders())->assertCreated()->json('data.campaign');
        $campaign = PartnerCampaign::findOrFail($created['id']);

        $this->assertNull($campaign->commission_bps);
        $this->assertSame(2000, $created['rate_bps']);

        // Rates that partners gave themselves before this change do not count.
        $campaign->update(['commission_bps' => 10000]);
        $this->assertSame(2000, $this->partner->rateFor('SUBSCRIPTION', $campaign));

        app(PartnerAdministrationService::class)->setCampaignRate($campaign, $this->admin, 3000, 'Agreed for the premiere');
        $this->assertSame(3000, $this->partner->rateFor('SUBSCRIPTION', $campaign->refresh()));
    }

    public function test_two_campaigns_can_share_a_name_and_be_paused(): void
    {
        Sanctum::actingAs($this->partner->user);
        $one = $this->postJson('/api/v1/partner/campaigns', ['name' => 'Radio'], $this->apiHeaders())->assertCreated()->json('data.campaign');
        $two = $this->postJson('/api/v1/partner/campaigns', ['name' => 'Radio'], $this->apiHeaders())->assertCreated()->json('data.campaign');
        $this->assertNotSame($one['referral_code'], $two['referral_code']);

        $this->putJson('/api/v1/partner/campaigns/'.$two['id'], ['status' => 'paused'], $this->apiHeaders())
            ->assertOk()->assertJsonPath('data.campaign.status', 'paused');
        $this->getJson('/api/v1/partner/campaigns', $this->apiHeaders())->assertOk()->assertJsonCount(2, 'data.campaigns');
    }

    public function test_earnings_under_review_are_not_released_and_can_be_taken_back(): void
    {
        $earning = $this->pay($this->viewer, 10000)['partner_earning'];
        $wallets = app(PartnerWalletService::class);
        $admin = app(PartnerAdministrationService::class);

        $admin->startEarningsReview($this->partner, $this->admin, 'Many sign-ups from one phone');
        $this->travel(1)->days();
        $this->assertSame(0, $wallets->markAvailable());

        $wallets->rejectEarning($earning, $this->admin, 'The viewer account was fake');
        $balances = $wallets->balances($this->partner->user);
        $this->assertSame('reversed', $earning->refresh()->status);
        $this->assertSame(0, $balances['pending_minor']);
        $this->assertSame(2000, $balances['reversed_minor']);

        $admin->endEarningsReview($this->partner, $this->admin, 'Checked the rest');
        $this->pay($this->referredViewer(), 10000);
        $this->travel(1)->days();
        $this->assertSame(1, $wallets->markAvailable());
    }

    public function test_the_inactivity_rule_is_off_by_default_and_ends_with_the_next_sign_up(): void
    {
        $activity = app(PartnerActivityService::class);
        PartnerAttribution::query()->update(['attributed_at' => now()->subDays(100)]);
        $this->assertSame(['lowered' => 0, 'restored' => 0], $activity->apply());

        $this->settings(['partner_inactive_after_days' => 60, 'partner_inactive_rate_bps' => 500]);
        $this->assertSame(1, $activity->apply()['lowered']);
        $this->assertSame(0, $activity->apply()['lowered']);
        $this->assertSame(500, $this->partner->rateFor('SUBSCRIPTION'));

        $this->travel(1)->seconds();
        app(PartnerAttributionService::class)->attribute(User::factory()->create(), 'OPENPARTNER', null);
        $this->assertSame(2000, $this->partner->rateFor('SUBSCRIPTION'));
    }

    public function test_an_admin_cannot_assign_a_repeat_payment_by_hand(): void
    {
        $viewer = User::factory()->create();
        $this->transaction($viewer, 10000);
        $this->travel(1)->minutes();
        $repeat = $this->transaction($viewer, 10000);
        $service = app(PartnerTransactionAssignmentService::class);

        $this->assertSame(0, $service->preview($repeat, $this->partner)['new_commission_minor']);
        $this->expectException(ValidationException::class);
        $service->assignUnattributed($repeat, $this->partner, $this->admin, 'Asked by the partner');
    }

    public function test_the_admin_page_can_end_a_boost_and_lower_a_rate(): void
    {
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $boost = app(PartnerAdministrationService::class)->createCommissionOverride(
            $this->partner, $this->admin, 4000, now()->subHour(), now()->addMonth(), 'Extended launch boost'
        );

        $page = Livewire::test(ViewPartner::class, ['record' => $this->partner->id])
            ->assertOk()->assertSee('Commission now: 40.00%')->assertSee('End now')
            ->callAction('endRateChange', ['reason' => 'Campaign is over'], ['change' => $boost->id])
            ->assertHasNoActionErrors();
        $this->assertSame(2000, $this->partner->rateFor('SUBSCRIPTION'));

        $page->callAction('lower_commission', [
            'percentage' => 5, 'transaction_type' => 'ALL', 'ends_at' => null, 'reason' => 'Fraud clicks',
        ])->assertHasNoActionErrors();
        $this->assertSame(500, $this->partner->rateFor('SUBSCRIPTION'));
    }

    private function referredViewer(): User
    {
        $viewer = User::factory()->create();
        PartnerAttribution::query()->create([
            'user_id' => $viewer->id,
            'partner_id' => $this->partner->id,
            'attribution_method' => 'referral_code',
            'referral_code' => $this->partner->referral_code,
            'attributed_at' => now(),
            'commission_valid_from' => now()->subMinute(),
            'commission_valid_until' => now()->addDays(180),
            'locked_at' => now(),
        ]);

        return $viewer;
    }

    private function transaction(User $viewer, int $amount, string $type = 'SUBSCRIPTION', string $status = 'SUCCESS'): PaymentTransaction
    {
        $gateway = PaymentGateway::query()->firstOrCreate(['code' => 'TEST'], [
            'name' => 'Test', 'slug' => 'test', 'type' => 'AUTOMATIC', 'display_name' => 'Test', 'is_active' => true,
        ]);

        return PaymentTransaction::query()->create([
            'user_id' => $viewer->id,
            'payment_gateway_id' => $gateway->id,
            'gateway_code' => 'TEST',
            'type' => $type,
            'transaction_ref' => 'NBX-'.str()->random(16),
            'amount' => $amount,
            'status' => $status,
        ]);
    }

    /** @return array<string, mixed> */
    private function pay(User $viewer, int $amount, string $type = 'SUBSCRIPTION'): array
    {
        $this->travel(1)->seconds();

        return app(RevenueAllocationService::class)->allocateFromTransaction($this->transaction($viewer, $amount, $type));
    }

    /** @param array<string, mixed> $values */
    private function settings(array $values): void
    {
        $settings = FinancialSetting::current() ?? new FinancialSetting(['currency' => 'UGX']);
        $settings->fill($values)->save();
    }

    /** @return array<string, string> */
    private function apiHeaders(): array
    {
        return ['X-API-KEY' => (string) config('api.key')];
    }
}
