<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AgentCard;
use App\Models\Profile;
use App\Models\User;
use App\Models\UsernameRedirect;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Changing a card's address by its owner, an admin or its agent; old addresses keep forwarding. */
class UsernameChangeTest extends TestCase
{
    use RefreshDatabase;

    private function owner(string $handle, UserRole $role = UserRole::User): User
    {
        $user = User::factory()->create(['role' => $role, 'status' => UserStatus::Active]);
        Profile::create(['user_id' => $user->id, 'username' => $handle, 'is_public' => true, 'version' => 1]);

        return $user->fresh();
    }

    /** Sign in as $user for the next request (the test client otherwise keeps the first user). */
    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web')->withHeader('Referer', $this->frontend());
    }

    private function frontend(): string
    {
        return 'http://'.trim(config('sanctum.stateful')[0]).'/dashboard';
    }

    public function test_owner_changes_their_address_and_the_old_one_forwards(): void
    {
        $user = $this->owner('oldshop');

        $this->actingAs($user, 'web')->withHeader('Referer', $this->frontend())
            ->patchJson('/api/v1/profile/username', ['username' => 'NewShop'])
            ->assertOk()
            ->assertJsonPath('data.username', 'newshop')
            ->assertJsonPath('data.previous_username', 'oldshop');

        $this->getJson('/api/v1/public/profiles/newshop')->assertOk();
        $this->getJson('/api/v1/public/profiles/oldshop')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'USERNAME_MOVED')
            ->assertJsonPath('error.details.username', 'newshop');
    }

    public function test_taken_reserved_and_badly_formed_names_are_refused(): void
    {
        $this->owner('brightline');
        $user = $this->owner('myshop');

        foreach (['brightline', 'login', 'my shop', 'ab', '-start'] as $bad) {
            $this->actingAs($user, 'web')->withHeader('Referer', $this->frontend())
                ->patchJson('/api/v1/profile/username', ['username' => $bad])
                ->assertStatus(422);
        }
        $this->assertSame('myshop', $user->profile->fresh()->username);
    }

    public function test_a_new_card_can_claim_an_old_address_and_its_redirect_goes_away(): void
    {
        $first = $this->owner('cafe');
        $this->as($first)
            ->patchJson('/api/v1/profile/username', ['username' => 'cafe-kochi'])->assertOk();
        $this->assertTrue(UsernameRedirect::where('old_username', 'cafe')->exists());

        $second = $this->owner('othercafe');
        $this->as($second)
            ->patchJson('/api/v1/profile/username', ['username' => 'cafe'])->assertOk();

        $this->assertFalse(UsernameRedirect::where('old_username', 'cafe')->exists());
        $this->getJson('/api/v1/public/profiles/cafe')->assertOk()->assertJsonPath('data.username', 'cafe');
    }

    public function test_admin_changes_any_card(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
        $user = $this->owner('client1');

        $this->actingAs($admin, 'web')->withHeader('Referer', $this->frontend())
            ->patchJson("/api/v1/admin/users/{$user->id}/username", ['username' => 'client-one'])
            ->assertOk()->assertJsonPath('data.username', 'client-one');
    }

    public function test_agent_changes_only_their_own_cards(): void
    {
        $agent = User::factory()->create(['role' => UserRole::Agent, 'status' => UserStatus::Active]);
        $otherAgent = User::factory()->create(['role' => UserRole::Agent, 'status' => UserStatus::Active]);
        $customer = $this->owner('agentclient');
        $card = AgentCard::create([
            'agent_id' => $agent->id, 'customer_user_id' => $customer->id, 'profile_id' => $customer->profile->id,
            'card_name' => 'Client', 'customer_name' => 'Client', 'status' => 'active',
        ]);

        $this->as($otherAgent)
            ->patchJson("/api/v1/agent/cards/{$card->id}/username", ['username' => 'stolen'])
            ->assertNotFound();

        $this->as($agent)
            ->patchJson("/api/v1/agent/cards/{$card->id}/username", ['username' => 'agent-client'])
            ->assertOk()->assertJsonPath('data.username', 'agent-client');
    }

    public function test_customers_cannot_use_admin_or_agent_routes(): void
    {
        $customer = $this->owner('plainuser');
        $victim = $this->owner('victim');

        $this->actingAs($customer, 'web')->withHeader('Referer', $this->frontend())
            ->patchJson("/api/v1/admin/users/{$victim->id}/username", ['username' => 'hacked'])
            ->assertForbidden();
        $this->assertSame('victim', $victim->profile->fresh()->username);
    }

    public function test_availability_check(): void
    {
        $this->owner('taken-name');
        $user = $this->owner('mine');

        $this->actingAs($user, 'web')->withHeader('Referer', $this->frontend())
            ->getJson('/api/v1/usernames/check?username=taken-name')
            ->assertOk()->assertJsonPath('data.available', false);
        $this->actingAs($user, 'web')->withHeader('Referer', $this->frontend())
            ->getJson('/api/v1/usernames/check?username=free-name')
            ->assertOk()->assertJsonPath('data.available', true);
        // Its own current name counts as available.
        $this->actingAs($user, 'web')->withHeader('Referer', $this->frontend())
            ->getJson('/api/v1/usernames/check?username=mine')
            ->assertOk()->assertJsonPath('data.available', true);
    }
}
