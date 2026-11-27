<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AgentCard;
use App\Models\AgentQuota;
use App\Models\Notification;
use App\Models\User;
use App\Models\ValidityPlan;
use App\Services\CardExpiryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/** Agent / franchise cards take one of the admin's plans; expired and expiring cards raise alerts. */
class CardExpiryTest extends TestCase
{
    use RefreshDatabase;

    private function as(User $user): self
    {
        $this->flushSession();
        Auth::forgetGuards();

        return $this->actingAs($user, 'web')->withHeader('Referer', 'http://'.trim(config('sanctum.stateful')[0]).'/agent/cards');
    }

    private function agent(): User
    {
        $agent = User::factory()->create(['role' => UserRole::Agent, 'status' => UserStatus::Active]);
        AgentQuota::create(['agent_id' => $agent->id, 'card_limit' => 10, 'cards_used' => 0, 'restore_on_delete' => true]);

        return $agent;
    }

    private function card(User $agent, string $username, ?string $planId): AgentCard
    {
        $id = $this->as($agent)->postJson('/api/v1/agent/cards', array_filter([
            'customer_name' => 'Customer '.$username,
            'customer_email' => $username.'@customer.test',
            'username' => $username,
            'password' => 'Password123!',
            'validity_plan_id' => $planId,
        ]))->assertCreated()->json('data.id');

        return AgentCard::findOrFail($id);
    }

    public function test_agent_picks_a_plan_and_the_card_gets_its_expiry(): void
    {
        $agent = $this->agent();
        $plans = $this->as($agent)->getJson('/api/v1/agent/cards/plans')->assertOk()->json('data');
        $year = collect($plans)->firstWhere('months', 12);
        $this->assertNotNull($year);

        $card = $this->card($agent, 'yearly', $year['id']);
        $customer = User::find($card->customer_user_id);
        $this->assertTrue($customer->expires_at->isSameDay(now()->addMonths(12)));
        $this->assertSame($year['name'], $customer->validity_label);

        // No plan = no expiry (as before).
        $this->assertNull(User::find($this->card($agent, 'forever', null)->customer_user_id)->expires_at);

        // Inactive or unknown plans are refused, and no credit is used.
        $off = ValidityPlan::where('months', 1)->first();
        $off->update(['is_active' => false]);
        $used = $agent->agentQuota->fresh()->cards_used;
        $this->as($agent)->postJson('/api/v1/agent/cards', [
            'customer_name' => 'X', 'customer_email' => 'x@customer.test', 'username' => 'xx-card', 'password' => 'Password123!',
            'validity_plan_id' => $off->id,
        ])->assertUnprocessable();
        $this->assertSame($used, $agent->agentQuota->fresh()->cards_used);
    }

    public function test_expired_and_expiring_cards_are_listed_and_notified_once(): void
    {
        $agent = $this->agent();
        $plan = collect($this->as($agent)->getJson('/api/v1/agent/cards/plans')->json('data'))->first();
        $expired = $this->card($agent, 'old-card', $plan['id']);
        $soon = $this->card($agent, 'soon-card', $plan['id']);
        $this->card($agent, 'fine-card', $plan['id']);
        User::whereKey($expired->customer_user_id)->update(['expires_at' => now()->subDays(2)]);
        User::whereKey($soon->customer_user_id)->update(['expires_at' => now()->addDays(3)]);

        $this->as($agent)->getJson('/api/v1/agent/cards/expiring')->assertOk()
            ->assertJsonPath('data.expired', 1)
            ->assertJsonPath('data.expiring', 1)
            ->assertJsonPath('data.cards.0.username', 'old-card');

        $service = app(CardExpiryService::class);
        $this->assertSame(2, $service->sendAlerts());
        $this->assertSame(0, $service->sendAlerts());
        $this->assertSame(2, Notification::where('user_id', $agent->id)->count());

        // Another agent sees none of these.
        $this->as($this->agent())->getJson('/api/v1/agent/cards/expiring')->assertOk()->assertJsonPath('data.expired', 0);
    }

    public function test_expired_cards_are_turned_off_and_renewal_turns_them_back_on(): void
    {
        $agent = $this->agent();
        $plan = collect($this->as($agent)->getJson('/api/v1/agent/cards/plans')->json('data'))->firstWhere('months', 12);
        $card = $this->card($agent, 'shop-card', $plan['id']);
        $hiddenByHand = $this->card($agent, 'hidden-card', $plan['id']);
        $this->as($agent)->postJson("/api/v1/agent/cards/{$hiddenByHand->id}/unpublish")->assertOk();

        $this->getJson('/api/v1/public/profiles/shop-card')->assertOk();

        // The plan runs out: even before the job runs, the public card is gone.
        User::whereIn('id', [$card->customer_user_id, $hiddenByHand->customer_user_id])->update(['expires_at' => now()->subHour()]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->getJson('/api/v1/public/profiles/shop-card')->assertNotFound();

        // The hourly job turns it off (only cards that were live).
        $this->artisan('cards:expire')->assertSuccessful();
        $this->assertFalse($card->profile->fresh()->is_public);
        $this->assertSame('inactive', $card->fresh()->status->value);
        $this->assertNull($hiddenByHand->profile->fresh()->expired_hidden_at);

        // The agent cannot simply publish it again.
        $this->as($agent)->postJson("/api/v1/agent/cards/{$card->id}/publish")->assertUnprocessable();

        // Renewing with a plan turns it back on; the card hidden by hand stays hidden.
        $admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
        foreach ([$card, $hiddenByHand] as $c) {
            $this->as($admin)->postJson("/api/v1/admin/users/{$c->customer_user_id}/renew", ['validity_plan_id' => $plan['id']])->assertOk();
        }
        $this->assertTrue($card->profile->fresh()->is_public);
        $this->assertNull($card->profile->fresh()->expired_hidden_at);
        $this->assertSame('active', $card->fresh()->status->value);
        $this->assertFalse($hiddenByHand->profile->fresh()->is_public);
        \Illuminate\Support\Facades\Cache::flush();
        $this->getJson('/api/v1/public/profiles/shop-card')->assertOk();

        // Running the job again changes nothing.
        $this->artisan('cards:expire')->expectsOutputToContain('Turned off 0')->assertSuccessful();
    }
}
