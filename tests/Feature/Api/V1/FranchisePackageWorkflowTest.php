<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AdminSale;
use App\Models\AgentCard;
use App\Models\FranchisePackagePurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Franchise packages end to end: the admin sells a one-time package of card credits, the franchise
 * sells cards at its own prices, and the two revenues never mix.
 *
 *   Admin revenue      = money received from franchises (package payments).
 *   Franchise revenue  = money from its own card customers.
 */
class FranchisePackageWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
    }

    private function as(User $user): self
    {
        $this->flushSession();
        Auth::forgetGuards();

        return $this->actingAs($user, 'web')->withHeader('Referer', 'http://'.trim(config('sanctum.stateful')[0]).'/dashboard');
    }

    private function createPackage(float $price = 25000, int $credits = 200, string $name = 'Starter 200'): string
    {
        return $this->as($this->admin)->postJson('/api/v1/admin/franchise-packages', [
            'name' => $name, 'price' => $price, 'card_credits' => $credits,
        ])->assertCreated()->json('data.id');
    }

    private function createFranchise(string $email, ?string $packageId = null, ?int $cardLimit = null): User
    {
        $body = ['name' => 'Franchise '.$email, 'email' => $email, 'password' => 'Password123!'];
        if ($packageId) {
            $body['franchise_package_id'] = $packageId;
        }
        if ($cardLimit !== null) {
            $body['card_limit'] = $cardLimit;
        }
        $id = $this->as($this->admin)->postJson('/api/v1/admin/franchises', $body)->assertCreated()->json('data.id');

        return User::findOrFail($id);
    }

    private function addPlan(User $owner, string $name, float $price, int $months = 12): string
    {
        return $this->as($owner)->postJson('/api/v1/franchise/card-plans', ['name' => $name, 'price' => $price, 'months' => $months])
            ->assertCreated()->json('data.id');
    }

    private function sellCard(User $actor, string $username, ?string $planId = null, ?float $amount = null)
    {
        $body = [
            'customer_name' => 'Customer '.$username,
            'customer_email' => $username.'@customer.test',
            'username' => $username,
            'password' => 'Password123!',
        ];
        if ($planId) {
            $body['franchise_plan_id'] = $planId;
        }
        if ($amount !== null) {
            $body['sale_amount'] = $amount;
        }

        return $this->as($actor)->postJson('/api/v1/franchise/cards', $body);
    }

    private function adminRevenue(): float
    {
        return (float) $this->as($this->admin)->getJson('/api/v1/admin/sales/overview')->assertOk()->json('data.all_time.total');
    }

    // ── The full scenario ────────────────────────────────────────────────────────────────────

    public function test_complete_package_to_card_sales_workflow(): void
    {
        // 1. Admin creates a ₹25,000 package with 200 card credits.
        $packageId = $this->createPackage(25000, 200);

        // 2. The franchise buys it. Buying bills it and gives the credits, but is NOT money received.
        $owner = $this->createFranchise('owner@kochi.test', $packageId);
        $this->assertSame(200, $owner->agentQuota->card_limit);
        $this->assertSame(0.0, $this->adminRevenue(), 'an unpaid package is not admin revenue');
        $billing = $this->as($this->admin)->getJson("/api/v1/admin/franchises/{$owner->id}/packages")->assertOk()->json('data');
        $this->assertEquals([25000, 0, 25000], [$billing['billing']['billed'], $billing['billing']['received'], $billing['billing']['due']]);
        $this->assertEquals(['card_limit' => 200, 'cards_used' => 0, 'remaining' => 200], $billing['credits']);

        //    It pays in two parts (partial + multiple payments), with method/reference/date kept.
        $this->as($this->admin)->postJson("/api/v1/admin/franchises/{$owner->id}/payments", [
            'amount' => 10000, 'method' => 'UPI', 'reference' => 'UPI-001', 'paid_on' => now()->subDay()->toDateString(),
        ])->assertCreated()->assertJsonPath('data.summary.due', 15000);
        $this->as($this->admin)->postJson("/api/v1/admin/franchises/{$owner->id}/payments", [
            'amount' => 15000, 'method' => 'Bank transfer', 'reference' => 'NEFT-778',
        ])->assertCreated()->assertJsonPath('data.summary.due', 0);

        // 3. Admin Accounts shows ₹25,000 received — once per payment, no duplicates.
        $this->assertSame(25000.0, $this->adminRevenue());
        $this->assertSame(2, AdminSale::where('user_id', $owner->id)->count());
        $payments = $this->as($this->admin)->getJson("/api/v1/admin/franchises/{$owner->id}/payments")->json('data.payments');
        $this->assertEqualsCanonicalizing(['UPI-001', 'NEFT-778'], array_column($payments, 'reference'));

        // 4. The franchise has 200 credits.
        $this->as($owner)->getJson('/api/v1/franchise/cards/limits')->assertOk()
            ->assertJsonPath('data.card_limit', 200)->assertJsonPath('data.remaining_credits', 200);

        // 5. The franchise creates three plans with its own prices.
        $basic = $this->addPlan($owner, 'Basic Card', 300);
        $premium = $this->addPlan($owner, 'Premium Card', 500);
        $business = $this->addPlan($owner, 'Business Card', 999, 24);
        $this->assertCount(3, $this->as($owner)->getJson('/api/v1/franchise/card-plans')->json('data'));

        // 6. It sells cards at its chosen prices (one with a typed discount).
        $this->sellCard($owner, 'cust-basic', $basic)->assertCreated()->assertJsonPath('data.sale_amount', '300.00');
        $this->sellCard($owner, 'cust-premium', $premium)->assertCreated()->assertJsonPath('data.plan_label', 'Premium Card');
        $this->sellCard($owner, 'cust-business', $business)->assertCreated();
        $this->sellCard($owner, 'cust-discount', $premium, 450)->assertCreated()->assertJsonPath('data.sale_amount', '450.00');

        $customer = User::where('email', 'cust-business@customer.test')->firstOrFail();
        $this->assertSame('Business Card', $customer->validity_label);
        $this->assertEquals(999, $customer->plan_price_paid);
        $this->assertTrue($customer->expires_at->between(now()->addMonths(24)->subDay(), now()->addMonths(24)->addDay()));
        $this->assertSame(0.0, (float) AgentCard::where('agent_id', $owner->id)->sum('revenue'), 'a package franchise pays no per-card charge');

        // 7. Franchise Accounts: its own sales, the package as an expense, and its profit.
        $e = $this->as($owner)->getJson('/api/v1/franchise/dashboard')->assertOk()->json('data.earnings');
        $this->assertEquals(300 + 500 + 999 + 450, $e['card_sales']);
        $this->assertEquals(25000, $e['package_expense']);
        $this->assertEquals(25000, $e['paid_to_admin']);
        $this->assertEquals(0, $e['due_to_admin']);
        $this->assertEquals(2249 - 25000, $e['gross_profit']);
        $this->assertSame(4, $e['cards_sold']);
        // What the 196 remaining credits can bring in at the average price sold so far (₹2,249 / 4).
        $this->assertEquals(562.25, $e['typical_card_price']);
        $this->assertEquals(round(562.25 * 196, 2), $e['credits_potential']);

        // 8. Admin Accounts still shows only the ₹25,000 received — no franchise customer sales.
        $this->assertSame(25000.0, $this->adminRevenue());

        // Fill the rest of the 200 credits.
        $owner->agentQuota->forceFill(['cards_used' => 199])->save();
        $this->sellCard($owner, 'cust-200', $basic)->assertCreated();
        $this->assertSame(200, $owner->agentQuota->fresh()->cards_used);

        // 9. The 201st card is refused and nothing is created.
        $this->sellCard($owner, 'cust-201', $basic)
            ->assertForbidden()->assertJsonPath('error.code', 'CARD_LIMIT_EXCEEDED');
        $this->assertNull(User::where('email', 'cust-201@customer.test')->first());
        $this->assertSame(200, $owner->agentQuota->fresh()->cards_used);

        // 10. Admin package figures add up.
        $s = $this->as($this->admin)->getJson('/api/v1/admin/franchise-packages/summary')->assertOk()->json('data');
        $this->assertEquals(25000, $s['received']);
        $this->assertEquals(25000, $s['package_sales']);
        $this->assertSame(1, $s['packages_sold']);
        $this->assertSame(1, $s['franchises_purchased']);
        $this->assertSame(200, $s['credits_allocated']);
        $this->assertSame(200, $s['cards_used']);
        $this->assertSame(0, $s['credits_remaining']);
        $this->assertEquals(0, $s['pending']);
        $this->assertSame(25000.0, $this->adminRevenue());
    }

    // ── Payments and Accounts ────────────────────────────────────────────────────────────────

    public function test_removing_a_payment_removes_its_revenue_and_reopens_the_balance(): void
    {
        $owner = $this->createFranchise('pay@fr.test', $this->createPackage(25000, 200));
        $paymentId = $this->as($this->admin)->postJson("/api/v1/admin/franchises/{$owner->id}/payments", ['amount' => 25000])
            ->assertCreated()->json('data.payment.id');
        $this->assertSame(25000.0, $this->adminRevenue());

        $this->as($this->admin)->deleteJson("/api/v1/admin/franchises/{$owner->id}/payments/{$paymentId}")
            ->assertOk()->assertJsonPath('data.summary.due', 25000);
        $this->assertSame(0.0, $this->adminRevenue());
        $this->assertSame(25000.0, (float) $this->as($this->admin)->getJson('/api/v1/admin/franchise-packages/summary')->json('data.pending'));
    }

    public function test_a_second_package_adds_credits_and_billing(): void
    {
        $small = $this->createPackage(5000, 20, 'Small 20');
        $owner = $this->createFranchise('two@fr.test', $this->createPackage(25000, 200));
        $this->as($this->admin)->postJson("/api/v1/admin/franchises/{$owner->id}/packages", ['franchise_package_id' => $small, 'note' => 'Top-up'])
            ->assertCreated();

        $this->assertSame(220, $owner->agentQuota->fresh()->card_limit);
        $data = $this->as($this->admin)->getJson("/api/v1/admin/franchises/{$owner->id}/packages")->json('data');
        $this->assertCount(2, $data['purchases']);
        $this->assertEquals(30000, $data['billing']['billed']);
        $this->assertSame(0.0, $this->adminRevenue());
    }

    public function test_cancelling_a_purchase_takes_credits_back_but_never_below_cards_made(): void
    {
        $owner = $this->createFranchise('cancel@fr.test', null, 2);
        $packageId = $this->createPackage(1000, 3, 'Tiny 3');
        $purchaseId = $this->as($this->admin)->postJson("/api/v1/admin/franchises/{$owner->id}/packages", ['franchise_package_id' => $packageId])
            ->assertCreated()->json('data.id');
        $this->assertSame(5, $owner->agentQuota->fresh()->card_limit);

        foreach (['cust-one', 'cust-two', 'cust-three'] as $u) {
            $this->sellCard($owner, $u, null, 100)->assertCreated();
        }
        // 3 cards made; taking 3 credits back would leave a limit of 2 < 3.
        $this->as($this->admin)->deleteJson("/api/v1/admin/franchises/{$owner->id}/packages/{$purchaseId}")->assertUnprocessable();
        $this->assertSame(5, $owner->agentQuota->fresh()->card_limit);

        // Admin can't lower the limit below cards made by hand either.
        $this->as($this->admin)->putJson("/api/v1/admin/franchises/{$owner->id}", ['card_limit' => 2])->assertUnprocessable();

        // Once a card is deleted (credit restored), cancelling is fine and the bill goes.
        $owner->agentQuota->forceFill(['cards_used' => 2])->save();
        $this->as($this->admin)->deleteJson("/api/v1/admin/franchises/{$owner->id}/packages/{$purchaseId}")->assertOk();
        $this->assertSame(2, $owner->agentQuota->fresh()->card_limit);
        $this->assertSame(0, FranchisePackagePurchase::where('franchise_id', $owner->id)->count());
    }

    public function test_package_catalogue_rules(): void
    {
        $packageId = $this->createPackage(25000, 200);
        $this->as($this->admin)->postJson('/api/v1/admin/franchise-packages', ['name' => 'Bad', 'price' => -1, 'card_credits' => 0])->assertUnprocessable();

        // Editing the catalogue never changes what a franchise already bought.
        $owner = $this->createFranchise('cat@fr.test', $packageId);
        $this->as($this->admin)->putJson("/api/v1/admin/franchise-packages/{$packageId}", ['price' => 30000, 'card_credits' => 250])->assertOk();
        $purchase = FranchisePackagePurchase::where('franchise_id', $owner->id)->sole();
        $this->assertEquals([25000, 200], [(float) $purchase->price, $purchase->card_credits]);

        // A sold package can only be deactivated; an inactive one can't be sold.
        $this->as($this->admin)->deleteJson("/api/v1/admin/franchise-packages/{$packageId}")->assertUnprocessable();
        $this->as($this->admin)->putJson("/api/v1/admin/franchise-packages/{$packageId}", ['is_active' => false])->assertOk();
        $this->as($this->admin)->postJson("/api/v1/admin/franchises/{$owner->id}/packages", ['franchise_package_id' => $packageId])->assertUnprocessable();

        // An unsold package can be deleted.
        $unused = $this->createPackage(100, 1, 'Unused');
        $this->as($this->admin)->deleteJson("/api/v1/admin/franchise-packages/{$unused}")->assertOk();

        // Only admins manage packages.
        $this->as($owner)->postJson('/api/v1/admin/franchise-packages', ['name' => 'X', 'price' => 1, 'card_credits' => 1])->assertForbidden();
    }

    // ── Franchise plans ──────────────────────────────────────────────────────────────────────

    public function test_franchise_plans_are_private_editable_and_can_be_deactivated(): void
    {
        $packageId = $this->createPackage(25000, 200);
        $a = $this->createFranchise('a@fr.test', $packageId);
        $b = $this->createFranchise('b@fr.test', $packageId);
        $planA = $this->addPlan($a, 'Premium Card', 500);
        $this->addPlan($b, 'Premium Card', 700); // same name in another franchise is fine

        // A can't see, edit or sell on B's plans, and vice versa.
        $this->assertSame(['Premium Card'], array_column($this->as($b)->getJson('/api/v1/franchise/card-plans')->json('data'), 'name'));
        $this->assertEquals(700, $this->as($b)->getJson('/api/v1/franchise/card-plans')->json('data.0.price'));
        $this->as($b)->putJson("/api/v1/franchise/card-plans/{$planA}", ['price' => 1])->assertNotFound();
        $this->sellCard($b, 'steal-plan', $planA)->assertUnprocessable();

        // Duplicate names within one franchise are refused.
        $this->as($a)->postJson('/api/v1/franchise/card-plans', ['name' => 'premium card', 'price' => 1, 'months' => 12])->assertUnprocessable();

        // Edit: new price applies to new sales only.
        $this->sellCard($a, 'before-edit', $planA)->assertCreated();
        $this->as($a)->putJson("/api/v1/franchise/card-plans/{$planA}", ['price' => 550])->assertOk();
        $this->sellCard($a, 'after-edit', $planA)->assertCreated()->assertJsonPath('data.sale_amount', '550.00');
        $this->assertEquals(500, AgentCard::whereHas('profile', fn ($q) => $q->where('username', 'before-edit'))->value('sale_amount'));

        // Sent empty = customer hasn't paid yet: stays empty (not the plan price) and is flagged.
        $this->as($a)->postJson('/api/v1/franchise/cards', [
            'customer_name' => 'Unpaid', 'customer_email' => 'unpaid@customer.test', 'username' => 'unpaid-card',
            'password' => 'Password123!', 'franchise_plan_id' => $planA, 'sale_amount' => null,
        ])->assertCreated()->assertJsonPath('data.sale_amount', null);
        $this->assertSame(1, $this->as($a)->getJson('/api/v1/franchise/dashboard')->json('data.earnings.cards_without_amount'));

        // Deactivate: no longer sellable, still listed for the owner.
        $this->as($a)->putJson("/api/v1/franchise/card-plans/{$planA}", ['is_active' => false])->assertOk();
        $this->sellCard($a, 'after-off', $planA)->assertUnprocessable();
        $this->assertFalse($this->as($a)->getJson('/api/v1/franchise/card-plans')->json('data.0.is_active'));

        // Franchise prices never change admin packages or admin revenue.
        $this->assertEquals(25000, \App\Models\FranchisePackage::findOrFail($packageId)->price);
        $this->assertSame(0.0, $this->adminRevenue());
    }

    public function test_staff_can_sell_on_plans_but_only_the_owner_manages_them(): void
    {
        $owner = $this->createFranchise('staffplans@fr.test', $this->createPackage(25000, 200));
        $plan = $this->addPlan($owner, 'Basic Card', 300);
        $staffId = $this->as($owner)->postJson('/api/v1/franchise/staff', [
            'name' => 'Staff', 'email' => 'staff@fr.test', 'password' => 'Password123!', 'commission_type' => 'fixed', 'commission_value' => 50,
        ])->assertCreated()->json('data.id');
        $staff = User::findOrFail($staffId);

        $this->assertCount(1, $this->as($staff)->getJson('/api/v1/franchise/card-plans')->json('data'));
        $this->as($staff)->postJson('/api/v1/franchise/card-plans', ['name' => 'Mine', 'price' => 1, 'months' => 1])->assertForbidden();
        $this->as($staff)->putJson("/api/v1/franchise/card-plans/{$plan}", ['price' => 1])->assertForbidden();

        $this->sellCard($staff, 'staff-sale', $plan)->assertCreated()
            ->assertJsonPath('data.sale_amount', '300.00')->assertJsonPath('data.staff_commission', '50.00');
    }

    public function test_renewing_on_a_franchise_plan_is_franchise_money(): void
    {
        $owner = $this->createFranchise('renew@fr.test', $this->createPackage(25000, 200));
        $plan = $this->addPlan($owner, 'Basic Card', 300, 6);
        $cardId = $this->sellCard($owner, 'renew-me', $plan)->assertCreated()->json('data.id');

        $this->as($owner)->postJson("/api/v1/franchise/cards/{$cardId}/renew", ['franchise_plan_id' => $plan])->assertOk();

        $this->assertEquals(300, \App\Models\FranchiseCardRenewal::where('agent_card_id', $cardId)->value('amount'));
        $this->assertEquals(600, $this->as($owner)->getJson('/api/v1/franchise/dashboard')->json('data.earnings.card_sales'));
        $this->assertSame(0.0, $this->adminRevenue());
    }

    public function test_a_franchise_needs_credits_or_a_package_when_created(): void
    {
        $this->as($this->admin)->postJson('/api/v1/admin/franchises', [
            'name' => 'None', 'email' => 'none@fr.test', 'password' => 'Password123!',
        ])->assertUnprocessable();
    }
}
