<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CreatorEarning;
use App\Models\CreatorPermission;
use App\Models\CreatorPlan;
use App\Models\Movie;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Models\VJ;
use App\Services\CreatorEarningsService;
use App\Services\PaymentApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A viewer who pays for a creator's film must get the film, and the creator
 * must be credited, in the same step.
 */
class CreatorSaleAccessTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('sales')]
    public function test_a_paid_film_opens_and_credits_its_creator(string $type, string $table): void
    {
        $creator = User::factory()->create();
        CreatorPlan::query()->firstOrCreate(['slug' => 'starter'], [
            'name' => 'Starter', 'is_active' => true, 'is_default' => true,
            'creator_share_bps' => 7000, 'narabox_share_bps' => 3000,
        ]);
        CreatorPermission::query()->updateOrCreate(['user_id' => $creator->id], [
            'identity_verified' => true, 'monetization_enabled' => true,
        ]);
        $vj = VJ::query()->create(['name' => 'VJ Test', 'slug' => 'vj-test', 'user_id' => $creator->id, 'is_verified' => true]);
        $movie = Movie::query()->create(['title' => 'Creator Film', 'slug' => 'creator-film', 'description' => 'A film.', 'release_year' => 2026, 'category_id' => Category::query()->firstOrCreate(['slug' => 'films'], ['name' => 'Films'])->id, 'vj_id' => $vj->id, 'is_active' => true]);
        $gateway = PaymentGateway::query()->create([
            'name' => 'Test', 'slug' => 'test', 'code' => 'TEST', 'type' => 'AUTOMATIC', 'display_name' => 'Test', 'is_active' => true,
        ]);
        $payment = PaymentTransaction::query()->create([
            'user_id' => User::factory()->create()->id,
            'payment_gateway_id' => $gateway->id, 'gateway_code' => 'TEST',
            'type' => $type, 'transaction_ref' => 'NBX-SALE-1', 'amount' => 5000, 'status' => 'PENDING',
            'transactionable_type' => Movie::class, 'transactionable_id' => $movie->id,
        ]);

        PaymentApprovalService::grantAccess($payment);

        $payment->refresh();
        $this->assertSame('SUCCESS', $payment->status);
        $this->assertNotNull($payment->access_granted_at);
        $this->assertDatabaseHas($table, ['user_id' => $payment->user_id, 'transaction_id' => $payment->id]);
        $earning = CreatorEarning::query()->where('transaction_id', $payment->id)->sole();
        $this->assertSame('Creator Film', $earning->title_snapshot);
        $this->assertGreaterThan(0, $earning->creator_amount_minor);
        $this->assertSame($earning->id, app(CreatorEarningsService::class)->allocateFromTransaction($payment)?->id);
    }

    public static function sales(): array
    {
        return ['rental' => ['RENT', 'user_rentals'], 'purchase' => ['BUY', 'user_purchases']];
    }
}
