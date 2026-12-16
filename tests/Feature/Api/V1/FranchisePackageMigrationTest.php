<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AdminSale;
use App\Models\AgentCommissionConfig;
use App\Models\FranchisePackagePurchase;
use App\Models\FranchisePayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The data fix in 2026_12_11_000001: an old one-time fee booked as admin revenue when it was set
 * becomes a bill (purchase row), and only money actually received stays as admin revenue.
 */
class FranchisePackageMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_old_fee_revenue_becomes_a_bill_and_payments_become_revenue(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Franchise, 'status' => UserStatus::Active]);
        AgentCommissionConfig::create(['agent_id' => $owner->id, 'card_price' => 0, 'agent_commission' => 0, 'admin_profit' => 0, 'franchise_fee' => 25000]);
        // How the old code left things: the unpaid fee counted as revenue, a payment that wasn't.
        AdminSale::create(['user_id' => $owner->id, 'plan_label' => 'Franchise fee', 'amount' => 25000, 'sale_date' => now()->toDateString()]);
        $payment = FranchisePayment::create(['franchise_id' => $owner->id, 'amount' => 10000, 'method' => 'UPI', 'paid_on' => now()->toDateString()]);
        $other = AdminSale::create(['user_id' => User::factory()->create()->id, 'plan_label' => '1 Year', 'amount' => 999, 'sale_date' => now()->toDateString()]);

        $migration = require database_path('migrations/2026_12_11_000001_create_franchise_packages_and_card_plans.php');
        foreach (['moveFeesToPurchases', 'bookReceivedPayments'] as $step) {
            (new \ReflectionMethod($migration, $step))->invoke($migration);
        }

        $bill = FranchisePackagePurchase::where('franchise_id', $owner->id)->sole();
        $this->assertTrue($bill->is_fee);
        $this->assertEquals(25000, $bill->price);
        $this->assertSame(0, $bill->card_credits);

        $sales = AdminSale::where('user_id', $owner->id)->get();
        $this->assertCount(1, $sales);
        $this->assertEquals(10000, $sales[0]->amount);
        $this->assertSame($payment->id, $sales[0]->franchise_payment_id);
        $this->assertNotNull(AdminSale::find($other->id), 'other sales are untouched');

        $this->assertEquals(15000, app(\App\Services\FranchiseBillingService::class)->summary($owner)['due']);
    }
}
