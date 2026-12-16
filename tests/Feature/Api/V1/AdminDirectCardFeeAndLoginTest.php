<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AccountSession;
use App\Models\AdminAuditLog;
use App\Models\AdminSale;
use App\Models\User;
use App\Models\ValidityPlan;
use App\Services\ValidityPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin Direct Cards: a custom price when creating, correcting the fee later (Accounts revenue
 * follows without double counting), and changing the customer's login. Also: changing an
 * agent's or franchise's login signs them out everywhere.
 */
class AdminDirectCardFeeAndLoginTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
        app(ValidityPlanService::class)->ensureDefaults();
    }

    private function asAdmin(): self
    {
        $this->flushSession();
        Auth::forgetGuards();

        return $this->actingAs($this->admin, 'web')
            ->withHeader('Referer', 'http://'.trim(config('sanctum.stateful')[0]).'/admin/my-links');
    }

    private function yearPlan(): ValidityPlan
    {
        return ValidityPlan::where('months', 12)->firstOrFail();
    }

    private function createCard(array $extra = []): User
    {
        $this->asAdmin()->postJson('/api/v1/admin/users', array_merge([
            'name' => 'Malabar Bakes',
            'email' => 'malabar@shop.test',
            'username' => 'malabar-bakes',
        ], $extra))->assertCreated();

        return User::where('email', $extra['email'] ?? 'malabar@shop.test')->firstOrFail();
    }

    /** Give $user a live API token, a browser session and a tracked device session. */
    private function logIn(User $user): void
    {
        $user->createToken('test');
        DB::table('sessions')->insert([
            'id' => Str::random(40), 'user_id' => $user->id, 'ip_address' => null, 'user_agent' => 'test',
            'payload' => '', 'last_activity' => time(),
        ]);
        AccountSession::create([
            'user_id' => $user->id, 'session_identifier' => Str::random(40), 'session_id' => Str::random(40),
            'last_activity_at' => now(),
        ]);
    }

    private function assertSignedOutEverywhere(User $user, ?string $oldRememberToken): void
    {
        $this->assertSame(0, $user->tokens()->count(), 'API tokens should be revoked');
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count(), 'browser sessions should be deleted');
        $this->assertSame(0, AccountSession::where('user_id', $user->id)->whereNull('revoked_at')->count(), 'device sessions should be revoked');
        $this->assertNotSame($oldRememberToken, $user->fresh()->getRememberToken(), 'remember-me token should rotate');
    }

    private function assertStillSignedIn(User $user): void
    {
        $this->assertSame(1, $user->tokens()->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $user->id)->count());
    }

    // ── Custom price on create ───────────────────────────────────────────────────────────────

    public function test_custom_price_overrides_the_plan_price_on_create(): void
    {
        $plan = $this->yearPlan();
        $user = $this->createCard(['validity_plan_id' => $plan->id, 'custom_price' => 450]);

        $this->assertSame(450.0, (float) $user->plan_price_paid);
        $this->assertSame($plan->name, $user->validity_label);
        $sales = AdminSale::where('user_id', $user->id)->get();
        $this->assertCount(1, $sales);
        $this->assertSame(450.0, (float) $sales[0]->amount);
        $this->assertSame($plan->id, $sales[0]->validity_plan_id);
    }

    public function test_without_custom_price_the_plan_price_is_used(): void
    {
        $plan = $this->yearPlan();
        $user = $this->createCard(['validity_plan_id' => $plan->id]);

        $this->assertSame((float) $plan->price, (float) $user->plan_price_paid);
        $this->assertSame((float) $plan->price, (float) AdminSale::where('user_id', $user->id)->sole()->amount);
    }

    public function test_custom_price_without_a_plan_is_recorded_as_a_card_sale(): void
    {
        $user = $this->createCard(['custom_price' => 299]);

        $this->assertNull($user->expires_at);
        $sale = AdminSale::where('user_id', $user->id)->sole();
        $this->assertSame(299.0, (float) $sale->amount);
        $this->assertSame('Card sale', $sale->plan_label);
        $this->assertNull($sale->validity_plan_id);
    }

    public function test_free_custom_price_records_no_revenue(): void
    {
        $user = $this->createCard(['validity_plan_id' => $this->yearPlan()->id, 'custom_price' => 0]);

        $this->assertSame(0.0, (float) $user->plan_price_paid);
        $this->assertSame(0, AdminSale::where('user_id', $user->id)->count());
    }

    public function test_negative_custom_price_is_refused(): void
    {
        $this->asAdmin()->postJson('/api/v1/admin/users', [
            'name' => 'X', 'email' => 'x@shop.test', 'username' => 'x-card', 'custom_price' => -5,
        ])->assertUnprocessable();
    }

    // ── Edit fee ─────────────────────────────────────────────────────────────────────────────

    public function test_editing_the_fee_updates_the_same_sale_without_duplicating_revenue(): void
    {
        $user = $this->createCard(['validity_plan_id' => $this->yearPlan()->id]);
        $saleId = AdminSale::where('user_id', $user->id)->sole()->id;

        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/fee", ['amount' => 650])
            ->assertOk()->assertJsonPath('data.plan_price_paid', 650);
        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/fee", ['amount' => 700])->assertOk();

        $this->assertSame(700.0, (float) $user->fresh()->plan_price_paid);
        $sales = AdminSale::where('user_id', $user->id)->get();
        $this->assertCount(1, $sales);
        $this->assertSame($saleId, $sales[0]->id);
        $this->assertSame(700.0, (float) $sales[0]->amount);
        $this->assertSame(700.0, (float) AdminSale::sum('amount'));
        $this->assertTrue(AdminAuditLog::where('action', 'user.fee_updated')->where('target_id', $user->id)->exists());
    }

    public function test_editing_the_fee_after_a_renewal_changes_only_the_latest_payment(): void
    {
        $plan = $this->yearPlan();
        $user = $this->createCard(['validity_plan_id' => $plan->id, 'custom_price' => 500]);
        $this->travel(1)->minutes();
        $this->asAdmin()->postJson("/api/v1/admin/users/{$user->id}/renew", ['validity_plan_id' => $plan->id])->assertOk();

        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/fee", ['amount' => 400])->assertOk();

        $amounts = AdminSale::where('user_id', $user->id)->orderBy('created_at')->pluck('amount')->map(fn ($a) => (float) $a)->all();
        $this->assertSame([500.0, 400.0], $amounts);
    }

    public function test_setting_a_fee_on_a_free_card_creates_one_sale_and_zero_removes_it(): void
    {
        $user = $this->createCard();
        $this->assertSame(0, AdminSale::where('user_id', $user->id)->count());

        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/fee", ['amount' => 250])->assertOk();
        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/fee", ['amount' => 300])->assertOk();
        $this->assertSame(300.0, (float) AdminSale::where('user_id', $user->id)->sole()->amount);

        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/fee", ['amount' => 0])->assertOk();
        $this->assertSame(0, AdminSale::where('user_id', $user->id)->count());
        $this->assertSame(0.0, (float) $user->fresh()->plan_price_paid);
    }

    public function test_fee_edit_is_refused_for_agent_cards_and_bad_amounts(): void
    {
        $agent = User::factory()->create(['role' => UserRole::Agent, 'status' => UserStatus::Active]);
        $agentCustomer = User::factory()->create(['role' => UserRole::User, 'agent_id' => $agent->id]);

        $this->asAdmin()->patchJson("/api/v1/admin/users/{$agentCustomer->id}/fee", ['amount' => 100])->assertUnprocessable();
        $this->asAdmin()->patchJson("/api/v1/admin/users/{$agent->id}/fee", ['amount' => 100])->assertUnprocessable();

        $user = $this->createCard();
        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/fee", ['amount' => -1])->assertUnprocessable();
        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/fee", [])->assertUnprocessable();
    }

    public function test_non_admins_cannot_edit_fees_or_logins(): void
    {
        $user = $this->createCard();
        $other = User::factory()->create(['role' => UserRole::User, 'status' => UserStatus::Active]);
        $this->flushSession();
        Auth::forgetGuards();
        $req = $this->actingAs($other, 'web')->withHeader('Referer', 'http://'.trim(config('sanctum.stateful')[0]).'/dashboard');

        $req->patchJson("/api/v1/admin/users/{$user->id}/fee", ['amount' => 1])->assertForbidden();
        $req->patchJson("/api/v1/admin/users/{$user->id}/credentials", ['password' => 'NewPassword123'])->assertForbidden();
    }

    // ── Admin Direct Card customer login ─────────────────────────────────────────────────────

    public function test_admin_changes_customer_email_and_password_and_they_are_signed_out(): void
    {
        $user = $this->createCard();
        $this->logIn($user);
        $remember = $user->fresh()->getRememberToken();

        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/credentials", [
            'email' => '  New@Shop.Test ',
            'password' => 'BrandNewPass1',
        ])->assertOk()->assertJsonPath('data.email', 'new@shop.test');

        $fresh = $user->fresh();
        $this->assertSame('new@shop.test', $fresh->email);
        $this->assertTrue(Hash::check('BrandNewPass1', $fresh->password));
        $this->assertNotNull($fresh->email_verified_at);
        $this->assertSignedOutEverywhere($user, $remember);

        $log = AdminAuditLog::where('action', 'user.credentials_updated')->where('target_id', $user->id)->sole();
        $this->assertTrue($log->metadata['password_changed']);
        $this->assertStringNotContainsString('BrandNewPass1', json_encode($log->metadata));
    }

    public function test_password_only_change_keeps_email_and_signs_out(): void
    {
        $user = $this->createCard();
        $this->logIn($user);

        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/credentials", ['password' => 'AnotherPass9'])->assertOk();

        $this->assertSame('malabar@shop.test', $user->fresh()->email);
        $this->assertTrue(Hash::check('AnotherPass9', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_customer_login_change_is_validated(): void
    {
        $user = $this->createCard();
        User::factory()->create(['email' => 'taken@shop.test']);

        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/credentials", ['email' => 'taken@shop.test'])->assertUnprocessable();
        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/credentials", ['email' => 'not-an-email'])->assertUnprocessable();
        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/credentials", ['password' => 'short'])->assertUnprocessable();
        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/credentials", [])->assertUnprocessable();
        // Its own current email is not "taken".
        $this->asAdmin()->patchJson("/api/v1/admin/users/{$user->id}/credentials", ['email' => 'malabar@shop.test', 'password' => 'NewPassword1'])->assertOk();

        $agent = User::factory()->create(['role' => UserRole::Agent, 'status' => UserStatus::Active]);
        $this->asAdmin()->patchJson("/api/v1/admin/users/{$agent->id}/credentials", ['password' => 'NewPassword1'])->assertUnprocessable();
    }

    // ── Agent / franchise login changes sign them out ────────────────────────────────────────

    private function makePartner(string $type): User
    {
        $id = $this->asAdmin()->postJson("/api/v1/admin/{$type}", [
            'name' => 'Partner', 'email' => "partner@{$type}.test", 'password' => 'Password123!',
            'card_limit' => 5, 'card_price' => 300, 'agent_commission' => 0,
        ])->assertCreated()->json('data.id');

        return User::findOrFail($id);
    }

    public function test_changing_agent_or_franchise_password_or_email_signs_them_out(): void
    {
        foreach (['agents', 'franchises'] as $type) {
            $partner = $this->makePartner($type);

            // Password change.
            $this->logIn($partner);
            $remember = $partner->fresh()->getRememberToken();
            $this->asAdmin()->putJson("/api/v1/admin/{$type}/{$partner->id}", ['password' => 'NewPassword123'])->assertOk();
            $this->assertTrue(Hash::check('NewPassword123', $partner->fresh()->password));
            $this->assertSignedOutEverywhere($partner, $remember);

            // Email change.
            DB::table('account_sessions')->where('user_id', $partner->id)->delete();
            $this->logIn($partner);
            $this->asAdmin()->putJson("/api/v1/admin/{$type}/{$partner->id}", ['email' => "moved@{$type}.test"])->assertOk();
            $this->assertSame("moved@{$type}.test", $partner->fresh()->email);
            $this->assertSignedOutEverywhere($partner, $remember);
        }
    }

    public function test_saving_an_agent_or_franchise_without_login_changes_keeps_them_signed_in(): void
    {
        foreach (['agents', 'franchises'] as $type) {
            $partner = $this->makePartner($type);
            $this->logIn($partner);

            // The edit form re-sends the same email (any case) with no password.
            $this->asAdmin()->putJson("/api/v1/admin/{$type}/{$partner->id}", [
                'name' => 'Renamed', 'email' => strtoupper($partner->email), 'card_limit' => 9,
            ])->assertOk();

            $this->assertSame('Renamed', $partner->fresh()->name);
            $this->assertStillSignedIn($partner);
        }
    }
}
