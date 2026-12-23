<?php

namespace Tests\Feature;

use App\Models\CreatorPayoutMethod;
use App\Models\Partner;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\PartnerAdministrationService;
use App\Services\PartnerTransactionAssignmentService;
use App\Services\PartnerWalletService;
use App\Services\PartnerWithdrawalService;
use App\Services\WithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PartnerAdministrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_temporary_commission_override_expires_back_to_base_rate(): void
    {
        [$partner, , $admin] = $this->partner();
        app(PartnerAdministrationService::class)->createCommissionOverride(
            $partner,
            $admin,
            3000,
            now()->subHour(),
            now()->addHour(),
            'Launch bonus'
        );

        $this->assertSame(3000, $partner->rateFor('SUBSCRIPTION', null, now()));
        $this->assertSame(2000, $partner->rateFor('SUBSCRIPTION', null, now()->addDay()));
        $this->assertSame(2550, \App\Services\MoneyService::share(8500, $partner->rateFor('SUBSCRIPTION')));
    }

    public function test_manual_adjustments_and_withdrawal_reservations_never_overwrite_a_balance(): void
    {
        [$partner, $owner, $admin] = $this->partner();
        $wallets = app(PartnerWalletService::class);
        $wallets->adjust($partner, 20000, 'Campaign bonus', null, $admin);
        $method = CreatorPayoutMethod::query()->create([
            'user_id' => $owner->id,
            'method_type' => 'mobile_money',
            'provider' => 'MTN',
            'protected_details' => ['phone_number' => '256770000000'],
            'is_verified' => true,
            'verification_status' => 'verified',
        ]);

        $withdrawal = app(PartnerWithdrawalService::class)->requestWithdrawal(
            $owner, $partner, $method, 10000, 'partner-withdrawal-test'
        );
        $this->assertSame(10000, $wallets->balances($owner)['available_minor']);
        $this->assertSame(10000, $wallets->balances($owner)['reserved_minor']);

        $same = app(PartnerWithdrawalService::class)->requestWithdrawal(
            $owner, $partner, $method, 10000, 'partner-withdrawal-test'
        );
        $this->assertSame($withdrawal->id, $same->id);

        app(WithdrawalService::class)->markFailed($withdrawal, 'Fake provider failure');
        $this->assertSame(20000, $wallets->balances($owner)['available_minor']);
        $this->assertSame(0, $wallets->balances($owner)['reserved_minor']);
        $this->assertDatabaseHas('creator_withdrawal_requests', [
            'id' => $withdrawal->id,
            'status' => 'failed',
            'failure_reason' => 'Fake provider failure',
        ]);
    }

    public function test_partner_withdrawal_success_moves_reserved_money_to_paid_only_after_confirmation(): void
    {
        [$partner, $owner, $admin] = $this->partner();
        $wallets = app(PartnerWalletService::class);
        $wallets->adjust($partner, 200000, 'Earned launch bonus', null, $admin);
        $method = CreatorPayoutMethod::query()->create([
            'user_id' => $owner->id,
            'method_type' => 'mobile_money',
            'provider' => 'MTN',
            'protected_details' => ['phone_number' => '256770000000'],
            'is_verified' => true,
            'verification_status' => 'verified',
        ]);
        $withdrawal = app(PartnerWithdrawalService::class)->requestWithdrawal(
            $owner, $partner, $method, 150000, 'partner-withdrawal-success'
        );

        $this->assertSame(50000, $wallets->balances($owner)['available_minor']);
        $this->assertSame(150000, $wallets->balances($owner)['reserved_minor']);
        $this->assertSame(0, $wallets->balances($owner)['paid_minor']);

        $withdrawal->update([
            'status' => 'processing',
            'gateway_used' => 'iotec',
            'gateway_reference' => 'FAKE-IOTEC-SUCCESS',
        ]);
        app(WithdrawalService::class)->confirmPaid(
            $withdrawal->fresh(),
            'FAKE-IOTEC-SUCCESS',
            null,
            true
        );

        $this->assertSame(0, $wallets->balances($owner)['reserved_minor']);
        $this->assertSame(50000, $wallets->balances($owner)['available_minor']);
        $this->assertSame(135000, $wallets->balances($owner)['paid_minor']);
        $this->assertSame(15000, $withdrawal->fresh()->fee_amount_minor);
        $this->assertSame(135000, $withdrawal->fresh()->net_amount_minor);
        $this->assertSame('paid', $withdrawal->fresh()->status);
        $this->assertNotNull($withdrawal->fresh()->provider_confirmed_at);
    }

    public function test_admin_can_assign_an_unattributed_successful_payment_without_duplicate_commission(): void
    {
        [$partner, $owner, $admin] = $this->partner();
        $viewer = User::factory()->create();
        $gateway = PaymentGateway::query()->create([
            'name' => 'Assignment Test', 'slug' => 'assignment-test', 'code' => 'ASSIGN',
            'type' => 'AUTOMATIC', 'display_name' => 'Assignment Test', 'is_active' => true,
        ]);
        $transaction = PaymentTransaction::query()->create([
            'user_id' => $viewer->id,
            'payment_gateway_id' => $gateway->id,
            'type' => 'SUBSCRIPTION',
            'transaction_ref' => 'MANUAL-ASSIGN-1',
            'amount' => 8500,
            'status' => 'SUCCESS',
        ]);

        $service = app(PartnerTransactionAssignmentService::class);
        $earning = $service->assignUnattributed($transaction, $partner, $admin, 'Support verified the referral chat.');

        $this->assertSame($partner->id, $earning->partner_id);
        $this->assertSame($owner->id, $earning->user_id);
        $this->assertSame($viewer->id, $earning->viewer_user_id);
        $this->assertSame(1700, $earning->partner_amount_minor);
        $this->assertDatabaseHas('partner_attributions', [
            'user_id' => $viewer->id,
            'partner_id' => $partner->id,
            'attribution_method' => 'manual_admin',
        ]);
        $this->assertSame($earning->id, $service->assignUnattributed($transaction, $partner, $admin, 'Retry')->id);
        $this->assertDatabaseCount('partner_earnings', 1);
    }

    public function test_admin_reassignment_reverses_old_commission_and_posts_one_corrected_commission(): void
    {
        [$partnerA, $ownerA, $admin] = $this->partner();
        $ownerB = User::factory()->create();
        $partnerB = Partner::query()->create([
            'user_id' => $ownerB->id,
            'display_name' => 'Correct Partner',
            'slug' => 'correct-partner',
            'referral_code' => 'CORRECTPARTNER',
            'status' => 'active',
            'default_commission_bps' => 3000,
            'minimum_payout_minor' => 10000,
        ]);
        $viewer = User::factory()->create();
        $gateway = PaymentGateway::query()->create([
            'name' => 'Reassignment Test', 'slug' => 'reassignment-test', 'code' => 'REASSIGN',
            'type' => 'AUTOMATIC', 'display_name' => 'Reassignment Test', 'is_active' => true,
        ]);
        $transaction = PaymentTransaction::query()->create([
            'user_id' => $viewer->id,
            'payment_gateway_id' => $gateway->id,
            'type' => 'SUBSCRIPTION',
            'transaction_ref' => 'MANUAL-REASSIGN-1',
            'amount' => 8500,
            'status' => 'SUCCESS',
        ]);
        $service = app(PartnerTransactionAssignmentService::class);
        $old = $service->assignUnattributed($transaction, $partnerA, $admin, 'Initial support evidence.');

        $corrected = $service->assignUnattributed($transaction, $partnerB, $admin, 'The referral chat proves Partner B acquired the viewer.');

        $this->assertSame('reversed', $old->fresh()->status);
        $this->assertSame(1700, $old->partner_amount_minor);
        $this->assertSame($partnerB->id, $corrected->partner_id);
        $this->assertSame(2550, $corrected->partner_amount_minor);
        $this->assertDatabaseCount('partner_earnings', 2);
        $this->assertDatabaseHas('partner_attributions', ['user_id' => $viewer->id, 'partner_id' => $partnerB->id]);
        $this->assertSame(0, app(PartnerWalletService::class)->balances($ownerA)['pending_minor']);
        $this->assertSame(1700, app(PartnerWalletService::class)->balances($ownerA)['reversed_minor']);
        $this->assertSame(2550, app(PartnerWalletService::class)->balances($ownerB)['pending_minor']);
        $this->assertDatabaseHas('creator_audit_logs', [
            'event' => 'partner.transaction_reassigned',
            'subject_user_id' => $ownerB->id,
        ]);
    }

    /** @return array{Partner, User, User} */
    private function partner(): array
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $partner = Partner::query()->create([
            'user_id' => $owner->id,
            'display_name' => 'Admin Test Partner',
            'slug' => 'admin-test-partner',
            'referral_code' => 'ADMINTEST',
            'status' => 'active',
            'default_commission_bps' => 2000,
            'minimum_payout_minor' => 10000,
        ]);

        return [$partner, $owner, $admin];
    }
}
