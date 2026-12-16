<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AgentCard;
use App\Models\User;
use App\Services\FranchiseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Franchises: the admin creates a franchise, the owner adds staff with a commission rule, staff
 * make cards (and only see their own), and the owner sees who made what and what each is owed.
 */
class FranchiseTest extends TestCase
{
    use RefreshDatabase;

    private function frontend(): string
    {
        return 'http://'.trim(config('sanctum.stateful')[0]).'/franchise/dashboard';
    }

    /** Sends the request as $user, starting from a clean sign-in each time. */
    private function as(User $user, array $session = []): self
    {
        // A new sign-in: the session would otherwise still hold the previous account's password hash
        // (AuthenticateSession logs out on a mismatch).
        $this->flushSession();
        Auth::forgetGuards();

        $request = $this->actingAs($user, 'web')->withHeader('Referer', $this->frontend());

        return $session ? $request->withSession($session) : $request;
    }

    private function makeFranchise(int $cardLimit = 10): User
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
        $id = $this->as($admin)->postJson('/api/v1/admin/franchises', [
            'name' => 'Kochi Cards',
            'email' => 'owner@kochi.test',
            'password' => 'Password123!',
            'card_limit' => $cardLimit,
            'card_price' => 300,
            'agent_commission' => 0,
        ])->assertCreated()->json('data.id');

        return User::findOrFail($id);
    }

    private function addStaff(User $owner, string $email, string $type, float $value): User
    {
        $id = $this->as($owner)->postJson('/api/v1/franchise/staff', [
            'name' => ucfirst(strtok($email, '@')),
            'email' => $email,
            'password' => 'Password123!',
            'commission_type' => $type,
            'commission_value' => $value,
        ])->assertCreated()->json('data.id');

        return User::findOrFail($id);
    }

    private function makeCard(User $actor, string $username, ?float $sale = 799): string
    {
        return $this->as($actor)->postJson('/api/v1/franchise/cards', [
            'customer_name' => 'Customer '.$username,
            'customer_email' => $username.'@customer.test',
            'username' => $username,
            'password' => 'Password123!',
            'sale_amount' => $sale,
        ])->assertCreated()->json('data.id');
    }

    public function test_staff_cards_are_tracked_with_their_commission_and_owner_sees_everything(): void
    {
        $owner = $this->makeFranchise();
        $this->assertSame(UserRole::Franchise, $owner->fresh()->role);

        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $biju = $this->addStaff($owner, 'biju@kochi.test', 'percentage', 10);

        $anuCard = $this->makeCard($anu, 'anu-first');
        $this->makeCard($anu, 'anu-second', null);
        $bijuCard = $this->makeCard($biju, 'biju-first');
        $this->makeCard($owner, 'owner-own');

        $this->assertSame($anu->id, AgentCard::find($anuCard)->created_by_id);
        $this->assertSame($owner->id, AgentCard::find($anuCard)->agent_id);
        $this->assertEquals(100, AgentCard::find($anuCard)->staff_commission);
        $this->assertEquals(79.90, AgentCard::find($bijuCard)->staff_commission);
        $this->assertSame(4, $owner->fresh()->agentQuota->cards_used);

        // Staff see only their own cards — and cannot open someone else's.
        $this->as($anu)->getJson('/api/v1/franchise/cards')->assertOk()->assertJsonPath('meta.total', 2);
        $this->as($anu)->getJson("/api/v1/franchise/cards/{$bijuCard}")->assertNotFound();
        $this->as($anu)->postJson("/api/v1/franchise/cards/{$bijuCard}/unpublish")->assertNotFound();

        // Owner sees every card, can filter by who made it, and sees each person's name.
        $this->as($owner)->getJson('/api/v1/franchise/cards')->assertOk()->assertJsonPath('meta.total', 4);
        $this->as($owner)->getJson("/api/v1/franchise/cards?created_by={$biju->id}")
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.created_by.name', 'Biju');

        // Pay Anu part of her commission; the owner's dashboard shows what is still owed.
        $this->as($owner)->postJson("/api/v1/franchise/staff/{$anu->id}/payments", ['amount' => 150])->assertCreated();
        $staff = collect($this->as($owner)->getJson('/api/v1/franchise/dashboard')->assertOk()->json('data.staff'))->keyBy('email');
        $this->assertEquals(200, $staff['anu@kochi.test']['earned']);
        $this->assertEquals(50, $staff['anu@kochi.test']['balance']);
        $this->assertSame(2, $staff['anu@kochi.test']['cards']);
        $this->assertEquals(79.9, $staff['biju@kochi.test']['balance']);

        // Owner earnings: 4 cards × ₹799 collected (one without an amount) − staff commission − ₹300 per card to Tapwo.
        $earn = $this->as($owner)->getJson('/api/v1/franchise/dashboard')->json('data.earnings');
        $this->assertEquals([2397, 279.9, 1200, 917.1], [$earn['collected'], $earn['staff_commission'], $earn['digicardo_cost'], $earn['net']]);

        // Anu's own dashboard shows only her numbers.
        $this->as($anu)->getJson('/api/v1/franchise/dashboard')->assertOk()
            ->assertJsonPath('data.is_owner', false)
            ->assertJsonPath('data.total_cards', 2)
            ->assertJsonPath('data.my_commission.balance', 50)
            ->assertJsonMissingPath('data.staff');

        // Changing the rule affects new cards only.
        $this->as($owner)->putJson("/api/v1/franchise/staff/{$anu->id}", ['commission_value' => 150])->assertOk();
        $this->assertEquals(100, AgentCard::find($anuCard)->staff_commission);
        $this->assertEquals(150, AgentCard::find($this->makeCard($anu, 'anu-third'))->staff_commission);
    }

    public function test_owner_only_actions_are_closed_to_staff(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $card = $this->makeCard($anu, 'anu-first');

        $this->as($anu)->getJson('/api/v1/franchise/staff')->assertForbidden();
        $this->as($anu)->postJson('/api/v1/franchise/staff', ['name' => 'X'])->assertForbidden();
        $this->as($anu)->deleteJson("/api/v1/franchise/cards/{$card}")->assertForbidden();
        $this->as($anu)->postJson("/api/v1/franchise/staff/{$anu->id}/payments", ['amount' => 500])->assertForbidden();

        // Staff cannot raise their own commission on a card.
        $this->as($anu)->putJson("/api/v1/franchise/cards/{$card}", ['staff_commission' => 999])->assertOk();
        $this->assertEquals(100, AgentCard::find($card)->staff_commission);
        // The owner can correct it.
        $this->as($owner)->putJson("/api/v1/franchise/cards/{$card}", ['staff_commission' => 120])->assertOk();
        $this->assertEquals(120, AgentCard::find($card)->staff_commission);
    }

    public function test_franchises_are_kept_apart(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $card = $this->makeCard($anu, 'anu-first');

        $other = User::factory()->create(['role' => UserRole::Franchise, 'status' => UserStatus::Active]);
        $this->as($other)->getJson("/api/v1/franchise/cards/{$card}")->assertNotFound();
        $this->as($other)->putJson("/api/v1/franchise/staff/{$anu->id}", ['commission_value' => 1])->assertNotFound();

        // Agents and customers have no franchise access, and franchise accounts no agent access.
        $agent = User::factory()->create(['role' => UserRole::Agent, 'status' => UserStatus::Active]);
        $customer = User::factory()->create(['role' => UserRole::User, 'status' => UserStatus::Active]);
        $this->as($agent)->getJson('/api/v1/franchise/dashboard')->assertForbidden();
        $this->as($customer)->getJson('/api/v1/franchise/dashboard')->assertForbidden();
        $this->as($owner)->getJson('/api/v1/agent/dashboard')->assertForbidden();
        $this->as($anu)->getJson('/api/v1/agent/dashboard')->assertForbidden();
    }

    public function test_sign_in_and_suspension(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);

        $this->flushSession();
        Auth::forgetGuards();
        $this->withHeader('Referer', $this->frontend())
            ->postJson('/api/v1/franchise/auth/login', ['email' => 'anu@kochi.test', 'password' => 'Password123!'])
            ->assertOk()->assertJsonPath('data.is_owner', false)->assertJsonPath('data.franchise.name', 'Kochi Cards');

        $this->flushSession();
        Auth::forgetGuards();
        $customer = User::factory()->create(['email' => 'cust@x.test', 'password' => 'Password123!']);
        $this->postJson('/api/v1/franchise/auth/login', ['email' => 'cust@x.test', 'password' => 'Password123!'])->assertForbidden();

        // Suspended staff are locked out; a suspended franchise locks out all its staff.
        $this->as($owner)->putJson("/api/v1/franchise/staff/{$anu->id}", ['status' => 'suspended'])->assertOk();
        $this->as($anu->fresh())->getJson('/api/v1/franchise/dashboard')->assertForbidden();
        $this->as($owner)->putJson("/api/v1/franchise/staff/{$anu->id}", ['status' => 'active'])->assertOk();
        $owner->update(['status' => UserStatus::Suspended]);
        $this->as($anu->fresh())->getJson('/api/v1/franchise/dashboard')->assertForbidden();
    }

    public function test_card_limit_is_shared_by_the_whole_franchise(): void
    {
        $owner = $this->makeFranchise(cardLimit: 1);
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $this->makeCard($anu, 'anu-first');

        $this->as($owner)->postJson('/api/v1/franchise/cards', [
            'customer_name' => 'One more',
            'customer_email' => 'more@customer.test',
            'username' => 'one-more',
            'password' => 'Password123!',
        ])->assertForbidden()->assertJsonPath('error.code', 'CARD_LIMIT_EXCEEDED');
    }

    public function test_staff_edit_a_card_and_return_to_the_franchise_panel(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $card = AgentCard::findOrFail($this->makeCard($anu, 'anu-first'));

        $this->as($anu)->postJson("/api/v1/franchise/cards/{$card->id}/impersonate")->assertOk()
            ->assertJsonPath('data.redirect_url', '/dashboard');

        // While the customer's card is open, the franchise panel still acts as Anu.
        $customer = User::findOrFail($card->customer_user_id);
        $this->as($customer, ['impersonator_agent_id' => $anu->id, 'impersonator_role' => 'franchise'])
            ->getJson('/api/v1/franchise/cards')->assertOk()->assertJsonPath('meta.total', 1);

        $this->as($customer, ['impersonator_agent_id' => $anu->id, 'impersonator_role' => 'franchise'])
            ->postJson('/api/v1/auth/stop-impersonation')->assertOk()
            ->assertJsonPath('data.redirect_url', '/franchise/cards');
    }

    public function test_admin_lists_franchises_separately_from_agents(): void
    {
        $owner = $this->makeFranchise();
        $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $admin = User::where('role', UserRole::Admin)->firstOrFail();

        $this->as($admin)->getJson('/api/v1/admin/franchises')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.staff_count', 1);
        $this->as($admin)->getJson('/api/v1/admin/agents')->assertOk()->assertJsonPath('meta.total', 0);
        $this->as($admin)->getJson("/api/v1/admin/franchises/{$owner->id}")->assertOk()
            ->assertJsonPath('data.staff.0.email', 'anu@kochi.test');

        $this->as($admin)->deleteJson("/api/v1/admin/franchises/{$owner->id}")->assertOk();
        $this->assertSoftDeleted('users', ['id' => $owner->id]);
        $this->assertSame(0, User::where('role', UserRole::FranchiseStaff)->count());
        $this->assertTrue(FranchiseService::isOwner($owner));
    }

    public function test_admin_opens_agent_and_franchise_panels_and_returns(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $agent = User::factory()->create(['role' => UserRole::Agent, 'status' => UserStatus::Active]);
        $admin = User::where('role', UserRole::Admin)->firstOrFail();

        $cases = [
            [$agent, '/agent/dashboard', "/admin/agents/{$agent->id}"],
            [$owner, '/franchise/dashboard', "/admin/franchises/{$owner->id}"],
            [$anu, '/franchise/dashboard', "/admin/franchises/{$owner->id}"],
        ];
        foreach ($cases as [$target, $panel, $back]) {
            $this->as($admin)->postJson("/api/v1/admin/users/{$target->id}/impersonate")->assertOk()
                ->assertJsonPath('data.redirect_url', $panel);

            $session = ['impersonator_admin_id' => $admin->id, 'impersonator_return_url' => $back];
            $this->as($target, $session)->getJson('/api/v1/auth/me')->assertOk()
                ->assertJsonPath('data.is_impersonated', true)->assertJsonPath('data.impersonator_role', 'admin');
            $this->as($target, $session)->postJson('/api/v1/auth/stop-impersonation')->assertOk()
                ->assertJsonPath('data.redirect_url', $back);
        }

        // A forged return address never leaves the admin console.
        $this->as($anu, ['impersonator_admin_id' => $admin->id, 'impersonator_return_url' => 'https://evil.test'])
            ->postJson('/api/v1/auth/stop-impersonation')->assertOk()->assertJsonPath('data.redirect_url', '/admin/my-links');
    }

    public function test_franchise_owner_has_a_landing_page_and_the_admin_sets_its_domain(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $admin = User::where('role', UserRole::Admin)->firstOrFail();

        $site = $this->as($owner)->getJson('/api/v1/franchise/site')->assertOk()->json('data.site');
        $this->assertNotEmpty($site['slug']);
        $this->as($owner)->putJson('/api/v1/franchise/site', ['content' => $site['content'] ?? [], 'slug' => 'kochi-digital'])->assertOk()
            ->assertJsonPath('data.site.slug', 'kochi-digital');
        // Logo size: one of four choices; anything else falls back to medium.
        $content = $this->as($owner)->getJson('/api/v1/franchise/site')->json('data.site.content');
        $content['brand']['logo_size'] = 'xl';
        $this->as($owner)->putJson('/api/v1/franchise/site', ['content' => $content])->assertOk()->assertJsonPath('data.site.content.brand.logo_size', 'xl');
        $content['brand']['logo_size'] = '400px; position:fixed';
        $this->as($owner)->putJson('/api/v1/franchise/site', ['content' => $content])->assertOk()->assertJsonPath('data.site.content.brand.logo_size', 'medium');
        $this->as($owner)->postJson('/api/v1/franchise/site/publish', ['published' => true])->assertOk();
        $this->as($owner)->getJson('/api/v1/franchise/leads')->assertOk();

        // Staff cannot touch the website.
        $this->as($anu)->getJson('/api/v1/franchise/site')->assertForbidden();
        $this->as($anu)->getJson('/api/v1/franchise/leads')->assertForbidden();

        // The admin sets the franchise's own domain, exactly as for an agent.
        $this->as($admin)->putJson("/api/v1/admin/agents/{$owner->id}/site/domain", ['domain' => 'cards.kochidigital.in'])->assertOk()
            ->assertJsonPath('data.site.domain', 'cards.kochidigital.in');
        $this->as($owner)->getJson('/api/v1/franchise/site')->assertOk()->assertJsonPath('data.site.domain', 'cards.kochidigital.in');

        // A plain customer is still not an "agent" for the admin site endpoints.
        $customer = User::factory()->create();
        $this->as($admin)->getJson("/api/v1/admin/agents/{$customer->id}/site")->assertNotFound();
    }

    public function test_admin_impersonates_only_admin_made_customers(): void
    {
        $owner = $this->makeFranchise();
        $card = AgentCard::findOrFail($this->makeCard($owner, 'owner-card'));
        $admin = User::where('role', UserRole::Admin)->firstOrFail();
        $ownCustomer = User::factory()->create(['role' => UserRole::User, 'status' => UserStatus::Active]);

        // A franchise/agent customer: open the franchise instead.
        $this->as($admin)->postJson("/api/v1/admin/users/{$card->customer_user_id}/impersonate")->assertForbidden();
        // A customer the admin made: fine.
        $this->as($admin)->postJson("/api/v1/admin/users/{$ownCustomer->id}/impersonate")->assertOk()
            ->assertJsonPath('data.redirect_url', '/dashboard');
    }

    public function test_back_to_admin_returns_to_the_page_impersonate_was_pressed_on(): void
    {
        $agent = User::factory()->create(['role' => UserRole::Agent, 'status' => UserStatus::Active]);
        $admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);

        foreach (['/admin/agents' => '/admin/agents', 'https://evil.test' => "/admin/agents/{$agent->id}", '//evil.test/admin' => "/admin/agents/{$agent->id}"] as $from => $expected) {
            $this->as($admin)->postJson("/api/v1/admin/users/{$agent->id}/impersonate?return_to=".urlencode($from))->assertOk();
            $back = $this->app['session.store']->get('impersonator_return_url');
            $this->assertSame($expected, $back, "from {$from}");
        }
    }

    public function test_admin_cards_list_can_show_only_admin_made_cards(): void
    {
        $owner = $this->makeFranchise();
        $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $this->makeCard($owner, 'owner-card');
        $admin = User::where('role', UserRole::Admin)->firstOrFail();
        $mine = User::factory()->create(['role' => UserRole::User, 'status' => UserStatus::Active]);

        $items = $this->as($admin)->getJson('/api/v1/admin/users?made_by=admin')->assertOk()->json('data.items');
        $this->assertSame([$mine->id], array_column($items, 'id'));
    }

    public function test_owner_credits_an_order_to_a_staff_member(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $biju = $this->addStaff($owner, 'biju@kochi.test', 'percentage', 10);
        $card = fn (array $extra, string $user) => array_merge([
            'customer_name' => 'Customer '.$user,
            'customer_email' => $user.'@customer.test',
            'username' => $user,
            'password' => 'Password123!',
            'sale_amount' => 1000,
        ], $extra);

        // Owner takes the card but credits Anu: Anu's card, Anu's ₹100.
        $id = $this->as($owner)->postJson('/api/v1/franchise/cards', $card(['taken_by_id' => $anu->id], 'for-anu'))->assertCreated()->json('data.id');
        $this->assertSame($anu->id, AgentCard::find($id)->created_by_id);
        $this->assertEquals(100, AgentCard::find($id)->staff_commission);
        $this->as($anu)->getJson("/api/v1/franchise/cards/{$id}")->assertOk();

        // Owner keeps it: no commission.
        $own = $this->as($owner)->postJson('/api/v1/franchise/cards', $card(['taken_by_id' => $owner->id], 'for-me'))->assertCreated()->json('data.id');
        $this->assertSame($owner->id, AgentCard::find($own)->created_by_id);
        $this->assertEquals(0, AgentCard::find($own)->staff_commission);

        // Re-assign Anu's card to Biju: Biju's 10% of 1000.
        $this->as($owner)->putJson("/api/v1/franchise/cards/{$id}", ['taken_by_id' => $biju->id])->assertOk();
        $this->assertSame($biju->id, AgentCard::find($id)->created_by_id);
        $this->assertEquals(100, AgentCard::find($id)->staff_commission);
        $this->as($anu)->getJson("/api/v1/franchise/cards/{$id}")->assertNotFound();
        $this->as($owner)->putJson("/api/v1/franchise/cards/{$id}", ['taken_by_id' => $owner->id])->assertOk();
        $this->assertEquals(0, AgentCard::find($id)->staff_commission);

        // Staff cannot credit someone else; someone outside the franchise is refused (no credit used).
        $byAnu = $this->as($anu)->postJson('/api/v1/franchise/cards', $card(['taken_by_id' => $biju->id], 'anu-own'))->assertCreated()->json('data.id');
        $this->assertSame($anu->id, AgentCard::find($byAnu)->created_by_id);
        $outsider = User::factory()->create(['role' => UserRole::FranchiseStaff, 'status' => UserStatus::Active]);
        $used = $owner->fresh()->agentQuota->cards_used;
        $this->as($owner)->postJson('/api/v1/franchise/cards', $card(['taken_by_id' => $outsider->id], 'bad-taker'))->assertUnprocessable();
        $this->assertSame($used, $owner->fresh()->agentQuota->cards_used);
    }

    public function test_analytics_page_numbers_are_scoped(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $anuCard = AgentCard::findOrFail($this->makeCard($anu, 'anu-shop', 799));
        $this->makeCard($owner, 'owner-shop', 1000);

        foreach ([['profile_view', 5], ['whatsapp_click', 2], ['profile_unique_view', 4]] as [$type, $n]) {
            \App\Models\AnalyticsDailyMetric::create([
                'profile_id' => $anuCard->profile_id, 'block_id' => '', 'date' => now()->toDateString(),
                'event_type' => $type, 'total_count' => $n, 'unique_count' => $n,
            ]);
        }

        $owner_ = $this->as($owner)->getJson('/api/v1/franchise/analytics?days=30')->assertOk();
        $owner_->assertJsonPath('data.totals.cards', 2)
            ->assertJsonPath('data.totals.views', 5)
            ->assertJsonPath('data.totals.taps', 2)
            ->assertJsonPath('data.totals.sales', 1799)
            ->assertJsonPath('data.top_cards.0.username', 'anu-shop')
            ->assertJsonCount(30, 'data.daily')
            ->assertJsonCount(12, 'data.monthly')
            ->assertJsonCount(2, 'data.people');
        $this->assertSame(2, collect($owner_->json('data.monthly'))->last()['cards']);

        // Staff: only their own card, no per-person table.
        $this->as($anu)->getJson('/api/v1/franchise/analytics')->assertOk()
            ->assertJsonPath('data.totals.cards', 1)
            ->assertJsonPath('data.totals.sales', 799)
            ->assertJsonCount(0, 'data.people');
    }

    public function test_franchise_renews_its_own_cards_and_admin_renewals_skip_them(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $biju = $this->addStaff($owner, 'biju@kochi.test', 'fixed', 100);
        $anuCard = AgentCard::findOrFail($this->makeCard($anu, 'anu-shop'));
        $bijuCard = AgentCard::findOrFail($this->makeCard($biju, 'biju-shop'));
        $admin = User::where('role', UserRole::Admin)->firstOrFail();
        app(\App\Services\ValidityPlanService::class)->ensureDefaults();
        $year = \App\Models\ValidityPlan::where('months', 12)->firstOrFail();

        // Both cards expired and were turned off by the hourly job.
        User::whereIn('id', [$anuCard->customer_user_id, $bijuCard->customer_user_id])->update(['expires_at' => now()->subDay()]);
        $this->artisan('cards:expire')->assertSuccessful();
        $this->assertFalse($anuCard->profile->fresh()->is_public);

        // An admin-made customer that also expired still shows in the admin renewals.
        $direct = User::factory()->create(['role' => UserRole::User, 'status' => UserStatus::Active, 'expires_at' => now()->subDay()]);
        $expired = collect($this->as($admin)->getJson('/api/v1/admin/users/expired')->assertOk()->json('data.users'))->pluck('id');
        $this->assertTrue($expired->contains($direct->id));
        $this->assertFalse($expired->contains($anuCard->customer_user_id));
        $this->assertFalse($expired->contains($bijuCard->customer_user_id));

        // Staff renew their own card; not someone else's.
        $this->as($anu)->postJson("/api/v1/franchise/cards/{$bijuCard->id}/renew", ['validity_plan_id' => $year->id])->assertNotFound();
        $this->as($anu)->postJson("/api/v1/franchise/cards/{$anuCard->id}/renew", ['validity_plan_id' => $year->id])->assertOk()
            ->assertJsonPath('data.status', 'active');
        $this->assertTrue($anuCard->profile->fresh()->is_public);
        $this->assertTrue(User::find($anuCard->customer_user_id)->expires_at->isSameDay(now()->addYear()));

        // Renewal money stays with the franchise: no staff commission, no card credit, no admin charge.
        $before = [$bijuCard->fresh()->staff_commission, $bijuCard->fresh()->revenue, $owner->fresh()->agentQuota->cards_used, \App\Models\AgentTransaction::count(), \App\Models\AdminSale::count()];

        // The owner renews any franchise card.
        $this->as($owner)->postJson("/api/v1/franchise/cards/{$bijuCard->id}/renew", ['validity_plan_id' => $year->id])->assertOk();
        $this->assertEquals($before, [$bijuCard->fresh()->staff_commission, $bijuCard->fresh()->revenue, $owner->fresh()->agentQuota->cards_used, \App\Models\AgentTransaction::count(), \App\Models\AdminSale::count()]);
        $this->assertTrue($bijuCard->profile->fresh()->is_public);

        // Unknown plan refused.
        $this->as($owner)->postJson("/api/v1/franchise/cards/{$bijuCard->id}/renew", ['validity_plan_id' => 'nope'])->assertUnprocessable();
    }

    public function test_admin_gives_each_franchise_its_own_plans_and_default(): void
    {
        $kochi = $this->makeFranchise();
        $admin = User::where('role', UserRole::Admin)->firstOrFail();
        $other = User::factory()->create(['role' => UserRole::Franchise, 'status' => UserStatus::Active]);
        \App\Models\AgentQuota::create(['agent_id' => $other->id, 'card_limit' => 5, 'cards_used' => 0, 'restore_on_delete' => true]);
        app(\App\Services\ValidityPlanService::class)->ensureDefaults();
        $p = fn (int $m) => \App\Models\ValidityPlan::where('months', $m)->firstOrFail()->id;

        // Nothing chosen yet: every active plan, 1 year is the default.
        $plans = collect($this->as($kochi)->getJson('/api/v1/franchise/cards/plans')->assertOk()->json('data'));
        $this->assertSame(7, $plans->count());
        $this->assertSame($p(12), $plans->firstWhere('is_default', true)['id']);

        // Kochi may sell only 6 months and 2 years, default 2 years.
        $this->as($admin)->putJson("/api/v1/admin/franchises/{$kochi->id}/plans", ['plan_ids' => [$p(6), $p(24)], 'default_plan_id' => $p(24)])->assertOk()
            ->assertJsonPath('data.custom', true);
        $plans = collect($this->as($kochi)->getJson('/api/v1/franchise/cards/plans')->json('data'));
        $this->assertEqualsCanonicalizing([$p(6), $p(24)], $plans->pluck('id')->all());
        $this->assertSame($p(24), $plans->firstWhere('is_default', true)['id']);

        // The other franchise is unaffected.
        $this->assertSame(7, count($this->as($other)->getJson('/api/v1/franchise/cards/plans')->json('data')));

        // A plan outside Kochi's list is refused for new cards (no credit used) and renewals.
        $used = $kochi->fresh()->agentQuota->cards_used;
        $this->as($kochi)->postJson('/api/v1/franchise/cards', [
            'customer_name' => 'Xavier', 'customer_email' => 'x@customer.test', 'username' => 'xx-plan', 'password' => 'Password123!',
            'validity_plan_id' => $p(12),
        ])->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['validity_plan_id']]]);
        $this->assertSame($used, $kochi->fresh()->agentQuota->cards_used);
        $card = $this->as($kochi)->postJson('/api/v1/franchise/cards', [
            'customer_name' => 'Yusuf', 'customer_email' => 'y@customer.test', 'username' => 'yy-plan', 'password' => 'Password123!',
            'validity_plan_id' => $p(6),
        ])->assertCreated()->json('data.id');
        $this->as($kochi)->postJson("/api/v1/franchise/cards/{$card}/renew", ['validity_plan_id' => $p(12)])->assertUnprocessable();
        $this->as($kochi)->postJson("/api/v1/franchise/cards/{$card}/renew", ['validity_plan_id' => $p(24)])->assertOk();

        // Default must be one of the ticked plans; an empty list goes back to all plans.
        $this->as($admin)->putJson("/api/v1/admin/franchises/{$kochi->id}/plans", ['plan_ids' => [$p(6)], 'default_plan_id' => $p(24)])->assertUnprocessable();
        $this->as($admin)->putJson("/api/v1/admin/franchises/{$kochi->id}/plans", ['plan_ids' => [], 'default_plan_id' => null])->assertOk()
            ->assertJsonPath('data.custom', false);
        $this->assertSame(7, count($this->as($kochi)->getJson('/api/v1/franchise/cards/plans')->json('data')));

        // Staff cannot change plans.
        $anu = $this->addStaff($kochi, 'anu@kochi.test', 'fixed', 100);
        $this->as($anu)->putJson("/api/v1/admin/franchises/{$kochi->id}/plans", ['plan_ids' => []])->assertForbidden();
    }

    public function test_deleting_a_card_takes_down_its_public_page_and_login(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $card = AgentCard::findOrFail($this->makeCard($anu, 'gone-card'));
        $used = $owner->fresh()->agentQuota->cards_used;

        $this->getJson('/api/v1/public/profiles/gone-card')->assertOk();

        // Staff cannot delete; the owner can.
        $this->as($anu)->deleteJson("/api/v1/franchise/cards/{$card->id}")->assertForbidden();
        $this->as($owner)->deleteJson("/api/v1/franchise/cards/{$card->id}")->assertOk();

        \Illuminate\Support\Facades\Cache::flush();
        $this->getJson('/api/v1/public/profiles/gone-card')->assertNotFound();
        $this->assertSoftDeleted('agent_cards', ['id' => $card->id]);
        $this->assertSoftDeleted('users', ['id' => $card->customer_user_id]);
        $this->assertSame($used - 1, $owner->fresh()->agentQuota->cards_used); // credit returned

        // The customer's email is free for a new card.
        $this->as($owner)->postJson('/api/v1/franchise/cards', [
            'customer_name' => 'Customer again', 'customer_email' => 'gone-card@customer.test',
            'username' => 'gone-card-2', 'password' => 'Password123!',
        ])->assertCreated();
    }

    public function test_owner_impersonates_staff_and_comes_back(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $biju = $this->addStaff($owner, 'biju@kochi.test', 'fixed', 100);
        $this->makeCard($anu, 'anu-shop');
        $this->makeCard($biju, 'biju-shop');

        $this->as($owner)->postJson("/api/v1/franchise/staff/{$anu->id}/impersonate")->assertOk()
            ->assertJsonPath('data.redirect_url', '/franchise/dashboard');

        // Inside Anu's panel: only her cards, flagged as viewed by the owner.
        $session = ['impersonator_franchise_owner_id' => $owner->id];
        $this->as($anu, $session)->getJson('/api/v1/franchise/cards')->assertOk()->assertJsonPath('meta.total', 1);
        $this->as($anu, $session)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.is_impersonated', true)->assertJsonPath('data.impersonator_role', 'franchise_owner');
        $this->as($anu, $session)->postJson('/api/v1/auth/stop-impersonation')->assertOk()
            ->assertJsonPath('data.redirect_url', '/franchise/staff');

        // Not someone else's staff, not suspended staff, and staff cannot impersonate.
        $other = User::factory()->create(['role' => UserRole::Franchise, 'status' => UserStatus::Active]);
        $this->as($other)->postJson("/api/v1/franchise/staff/{$anu->id}/impersonate")->assertNotFound();
        $this->as($anu)->postJson("/api/v1/franchise/staff/{$biju->id}/impersonate")->assertForbidden();
        $this->as($owner)->putJson("/api/v1/franchise/staff/{$biju->id}", ['status' => 'suspended'])->assertOk();
        $this->as($owner)->postJson("/api/v1/franchise/staff/{$biju->id}/impersonate")->assertUnprocessable();
    }

    public function test_staff_hand_over_collected_cash_and_the_owner_confirms(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 100);
        $this->makeCard($anu, 'anu-1', 799);
        $this->makeCard($anu, 'anu-2', 799);   // collected 1598, commission 200 → owes 1398
        $cashOf = fn () => collect($this->as($owner)->getJson('/api/v1/franchise/staff')->json('data'))->firstWhere('email', 'anu@kochi.test');

        $this->assertEquals([1598, 200, 1398, 1398], [$cashOf()['sales'], $cashOf()['earned'], $cashOf()['to_hand_over'], $cashOf()['cash_due']]);

        // Anu hands over ₹1000: pending until the owner confirms.
        $id = $this->as($anu)->postJson('/api/v1/franchise/handovers', ['amount' => 1000, 'method' => 'Cash'])->assertCreated()
            ->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->assertEquals([1398, 1000], [$cashOf()['cash_due'], $cashOf()['pending_handover']]);
        $this->as($owner)->getJson('/api/v1/franchise/dashboard')->assertJsonPath('data.pending_handovers', 1)
            ->assertJsonPath('data.cash_with_staff', 1398);

        // Staff cannot confirm their own entry; the owner confirms.
        $this->as($anu)->postJson("/api/v1/franchise/handovers/{$id}/confirm")->assertForbidden();
        $this->as($owner)->postJson("/api/v1/franchise/handovers/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->as($owner)->postJson("/api/v1/franchise/handovers/{$id}/confirm")->assertUnprocessable();
        $this->assertEquals([398, 1000], [$cashOf()['cash_due'], $cashOf()['handed_over']]);
        $this->as($anu)->getJson('/api/v1/franchise/dashboard')->assertJsonPath('data.my_commission.cash_due', 398);

        // A wrong entry is rejected and does not count; staff cannot delete a decided entry.
        $bad = $this->as($anu)->postJson('/api/v1/franchise/handovers', ['amount' => 500])->json('data.id');
        $this->as($owner)->postJson("/api/v1/franchise/handovers/{$bad}/reject", ['reason' => 'Not received'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertEquals(398, $cashOf()['cash_due']);
        $this->as($anu)->deleteJson("/api/v1/franchise/handovers/{$id}")->assertForbidden();

        // The owner records the rest as received (confirmed at once): Anu is settled.
        $this->as($owner)->postJson('/api/v1/franchise/handovers', ['amount' => 398, 'staff_id' => $anu->id])->assertCreated()->assertJsonPath('data.status', 'confirmed');
        $this->assertEquals(0, $cashOf()['cash_due']);

        // Staff see only their own entries; a staff member cannot record for someone else.
        $this->assertSame(3, $this->as($anu)->getJson('/api/v1/franchise/handovers')->json('meta.total'));
        $this->as($anu)->postJson('/api/v1/franchise/handovers', ['amount' => 10, 'staff_id' => $owner->id])->assertUnprocessable();
    }

    public function test_staff_add_a_missing_amount_once(): void
    {
        $owner = $this->makeFranchise();
        $biju = $this->addStaff($owner, 'biju@kochi.test', 'percentage', 10);
        $card = AgentCard::findOrFail($this->makeCard($biju, 'no-amount', null));
        $this->assertEquals(0, $card->staff_commission);

        $this->as($biju)->putJson("/api/v1/franchise/cards/{$card->id}", ['sale_amount' => 999])->assertOk();
        $this->assertEquals([999, 99.9], [$card->fresh()->sale_amount, $card->fresh()->staff_commission]);

        // Once set, staff cannot change it (the owner can).
        $this->as($biju)->putJson("/api/v1/franchise/cards/{$card->id}", ['sale_amount' => 5])->assertOk();
        $this->assertEquals(999, $card->fresh()->sale_amount);
    }

    public function test_franchise_with_a_one_time_fee_pays_nothing_per_card(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
        $id = $this->as($admin)->postJson('/api/v1/admin/franchises', [
            'name' => 'Fee Franchise', 'email' => 'fee@fr.test', 'password' => 'Password123!',
            'card_limit' => 100, 'franchise_fee' => 50000,
        ])->assertCreated()->json('data.id');
        $owner = User::findOrFail($id);
        $this->assertEquals([50000, 0], [$owner->commissionConfig->franchise_fee, $owner->commissionConfig->card_price]);

        $card = AgentCard::findOrFail($this->makeCard($owner, 'fee-card', 799));
        $this->assertEquals(0, $card->revenue);
        $this->assertEquals(0, $this->as($owner)->getJson('/api/v1/franchise/dashboard')->json('data.earnings.digicardo_cost'));

        // An empty price never becomes a hidden ₹500.
        $id2 = $this->as($admin)->postJson('/api/v1/admin/franchises', [
            'name' => 'No Price', 'email' => 'noprice@fr.test', 'password' => 'Password123!', 'card_limit' => 5,
        ])->assertCreated()->json('data.id');
        $this->assertEquals(0, User::find($id2)->commissionConfig->card_price);

        // Switch the first one to ₹200 per card.
        $this->as($admin)->putJson("/api/v1/admin/franchises/{$owner->id}", ['franchise_fee' => null, 'card_price' => 200])->assertOk();
        $cfg = $owner->fresh()->commissionConfig;
        $this->assertNull($cfg->franchise_fee);
        $this->assertEquals(200, $cfg->card_price);
    }

    public function test_franchise_fee_is_admin_income_once_paid_and_franchises_never_earn_agent_commission(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
        // No agent_commission sent: a franchise must not get the agents' ₹200 default.
        $id = $this->as($admin)->postJson('/api/v1/admin/franchises', [
            'name' => 'Fee Franchise', 'email' => 'fee@fr.test', 'password' => 'Password123!',
            'card_limit' => 100, 'franchise_fee' => 50000,
        ])->assertCreated()->json('data.id');
        $owner = User::findOrFail($id);
        $this->assertEquals(0, $owner->commissionConfig->agent_commission);

        // The fee is BILLED once (one purchase row that follows later changes) but is not admin
        // revenue until the franchise pays it.
        $fee = fn () => \App\Models\FranchisePackagePurchase::where('franchise_id', $owner->id)->where('is_fee', true);
        $revenue = fn () => \App\Models\AdminSale::where('user_id', $owner->id);
        $this->assertEquals(50000, $fee()->value('price'));
        $this->assertSame(0, $revenue()->count());
        $this->as($admin)->putJson("/api/v1/admin/franchises/{$owner->id}", ['franchise_fee' => 60000, 'agent_commission' => 999])->assertOk();
        $this->assertSame(1, $fee()->count());
        $this->assertEquals(60000, $fee()->value('price'));
        $this->assertEquals(0, $owner->fresh()->commissionConfig->agent_commission);
        $this->assertEquals(60000, $this->as($admin)->getJson("/api/v1/admin/franchises/{$owner->id}/payments")->json('data.summary.due'));

        // Paying it makes it admin income (Accounts and analytics), once.
        $this->as($admin)->postJson("/api/v1/admin/franchises/{$owner->id}/payments", ['amount' => 60000])->assertCreated();
        $this->assertEquals(60000, $revenue()->sum('amount'));
        $this->assertEquals(60000, $this->as($admin)->getJson('/api/v1/admin/analytics/platform')->assertOk()->json('data.money_monthly.11.franchises'));

        // A franchise card adds nothing to the agents' commission or "pending payments".
        $this->makeCard($owner, 'fee-card', 799);
        $agentId = $this->as($admin)->postJson('/api/v1/admin/agents', [
            'name' => 'Agent A', 'email' => 'agent-a@test.test', 'password' => 'Password123!', 'card_limit' => 5,
        ])->assertCreated()->json('data.id');
        $this->as(User::findOrFail($agentId))->postJson('/api/v1/agent/cards', [
            'customer_name' => 'Agent Customer', 'customer_email' => 'ac@customer.test', 'username' => 'agent-cust', 'password' => 'Password123!',
        ])->assertCreated();
        $fin = $this->as($admin)->getJson('/api/v1/admin/agent-finance/dashboard')->assertOk()->json('data');
        $this->assertEquals([1, 500, 200, 200], [$fin['total_cards_sold'], $fin['total_revenue'], $fin['total_commission'], $fin['pending_payments']]);

        // Switching to per card removes the fee bill; money already received stays admin revenue.
        $this->as($admin)->putJson("/api/v1/admin/franchises/{$owner->id}", ['franchise_fee' => null, 'card_price' => 200])->assertOk();
        $this->assertSame(0, $fee()->count());
        $this->assertEquals(60000, $revenue()->sum('amount'));
    }

    public function test_renewal_money_goes_to_the_franchise_and_staff_hand_it_over_in_full(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 200);
        app(\App\Services\ValidityPlanService::class)->ensureDefaults();
        $year = \App\Models\ValidityPlan::where('months', 12)->firstOrFail();

        // Anu sells a card for ₹1000 and keeps ₹200 commission: ₹800 to hand over.
        $card = $this->makeCard($anu, 'anu-shop', 1000);
        $mine = fn () => $this->as($anu)->getJson('/api/v1/franchise/dashboard')->assertOk()->json('data.my_commission');
        $this->assertEquals(800, $mine()['cash_due']);

        // She renews it for ₹500 (no commission on renewals): she now holds ₹1300 of franchise money.
        $this->as($anu)->postJson("/api/v1/franchise/cards/{$card}/renew", ['validity_plan_id' => $year->id, 'amount' => 500])->assertOk();
        $this->assertEquals([500, 1300, 1300], [$mine()['renewals'], $mine()['to_hand_over'], $mine()['cash_due']]);
        $this->assertEquals(200, AgentCard::find($card)->staff_commission);

        // The owner renews another card with the plan price (default amount).
        $own = $this->makeCard($owner, 'owner-shop', 700);
        $this->as($owner)->postJson("/api/v1/franchise/cards/{$own}/renew", ['validity_plan_id' => $year->id])->assertOk();
        $earn = $this->as($owner)->getJson('/api/v1/franchise/dashboard')->json('data.earnings');
        $renewals = 500 + (float) $year->price;
        // Collected 1700 + renewals − ₹200 commission − 2 × ₹300 per card to Tapwo.
        $this->assertEquals([1700, $renewals, 200, 600, 1700 + $renewals - 200 - 600], [$earn['collected'], $earn['renewals'], $earn['staff_commission'], $earn['digicardo_cost'], $earn['net']]);
        $this->assertEquals(1700 + $renewals, $this->as($owner)->getJson('/api/v1/franchise/analytics')->assertOk()->json('data.totals.sales'));

        // She hands over ₹1300 and the owner confirms: nothing left with her.
        $hid = $this->as($anu)->postJson('/api/v1/franchise/handovers', ['amount' => 1300])->assertCreated()->json('data.id');
        $this->as($owner)->postJson("/api/v1/franchise/handovers/{$hid}/confirm")->assertOk();
        $this->assertEquals(0, $mine()['cash_due']);
        $staff = collect($this->as($owner)->getJson('/api/v1/franchise/dashboard')->json('data.staff'))->keyBy('email');
        $this->assertEquals([500, 0], [$staff['anu@kochi.test']['renewals'], $staff['anu@kochi.test']['cash_due']]);
        $this->assertEquals(0, $this->as($owner)->getJson('/api/v1/franchise/dashboard')->json('data.cash_with_staff'));
    }

    public function test_admin_renewal_is_recorded_as_a_sale(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
        app(\App\Services\ValidityPlanService::class)->ensureDefaults();
        $plan = \App\Models\ValidityPlan::where('price', '>', 0)->firstOrFail();
        $customer = User::factory()->create(['role' => UserRole::User, 'status' => UserStatus::Active, 'expires_at' => now()->subDay()]);

        $this->as($admin)->postJson("/api/v1/admin/users/{$customer->id}/renew", ['validity_plan_id' => $plan->id])->assertOk();
        $sale = \App\Models\AdminSale::where('user_id', $customer->id)->firstOrFail();
        $this->assertEquals((float) $plan->price, (float) $sale->amount);
        $this->assertStringContainsString('renewal', $sale->plan_label);
    }

    public function test_removed_staff_stay_listed_until_their_cash_is_settled(): void
    {
        $owner = $this->makeFranchise();
        $anu = $this->addStaff($owner, 'anu@kochi.test', 'fixed', 200);
        $this->makeCard($anu, 'anu-shop', 1000); // ₹800 to hand over

        $this->as($owner)->deleteJson("/api/v1/franchise/staff/{$anu->id}")->assertOk();
        $row = collect($this->as($owner)->getJson('/api/v1/franchise/staff')->assertOk()->json('data'))->firstWhere('id', $anu->id);
        $this->assertNotNull($row);
        $this->assertTrue($row['removed']);
        $this->assertSame('anu@kochi.test', $row['email']);
        $this->assertEquals(800, $row['cash_due']);
        $this->assertEquals(800, $this->as($owner)->getJson('/api/v1/franchise/dashboard')->json('data.cash_with_staff'));

        // The owner can still record the cash she brings back; once settled she drops off the list.
        $this->as($owner)->postJson('/api/v1/franchise/handovers', ['staff_id' => $anu->id, 'amount' => 800])->assertCreated();
        $this->assertNull(collect($this->as($owner)->getJson('/api/v1/franchise/staff')->json('data'))->firstWhere('id', $anu->id));
        // A removed login cannot be opened or edited.
        $this->as($owner)->postJson("/api/v1/franchise/staff/{$anu->id}/impersonate")->assertNotFound();
    }

    public function test_admin_records_what_a_franchise_has_paid(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
        $feeId = $this->as($admin)->postJson('/api/v1/admin/franchises', [
            'name' => 'Fee Franchise', 'email' => 'fee@fr.test', 'password' => 'Password123!', 'card_limit' => 10, 'franchise_fee' => 50000,
        ])->assertCreated()->json('data.id');
        $perCard = $this->makeFranchise(); // ₹300 per card
        $this->makeCard($perCard, 'pc-one');
        $this->makeCard($perCard, 'pc-two');

        $this->as($admin)->postJson("/api/v1/admin/franchises/{$feeId}/payments", ['amount' => 20000, 'method' => 'UPI'])->assertCreated()
            ->assertJsonPath('data.summary.due', 30000);
        $this->as($admin)->getJson("/api/v1/admin/franchises/{$perCard->id}")->assertOk()
            ->assertJsonPath('data.billing.billed', 600)->assertJsonPath('data.billing.due', 600);
        $pid = $this->as($admin)->postJson("/api/v1/admin/franchises/{$perCard->id}/payments", ['amount' => 600])->assertCreated()->json('data.payment.id');
        $this->as($admin)->postJson("/api/v1/admin/franchises/{$perCard->id}/payments", ['amount' => 0])->assertUnprocessable();

        $rows = collect($this->as($admin)->getJson('/api/v1/admin/franchises')->assertOk()->json('data'))->keyBy('id');
        $this->assertEquals([50000, 20000, 30000], [$rows[$feeId]['billing']['billed'], $rows[$feeId]['billing']['received'], $rows[$feeId]['billing']['due']]);
        $this->assertEquals(0, $rows[$perCard->id]['billing']['due']);

        // A payment recorded by mistake can be removed; another franchise's payment id is not found.
        $this->as($admin)->deleteJson("/api/v1/admin/franchises/{$feeId}/payments/{$pid}")->assertNotFound();
        $this->as($admin)->deleteJson("/api/v1/admin/franchises/{$perCard->id}/payments/{$pid}")->assertOk()->assertJsonPath('data.summary.due', 600);

        // Franchise owners cannot use these admin endpoints.
        $this->as($perCard)->getJson("/api/v1/admin/franchises/{$perCard->id}/payments")->assertForbidden();
    }
}
