<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AgentCard;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_retrieve_overview_metrics(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $response = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/overview');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    'metrics' => [
                        'users' => ['total', 'active', 'suspended'],
                        'profiles' => ['total', 'under_review', 'restricted_or_suspended'],
                        'reports' => ['open', 'investigating', 'total_pending'],
                    ],
                    'recent_actions',
                ],
            ]);
    }

    public function test_non_admin_cannot_access_admin_overview(): void
    {
        $user = User::factory()->create(['role' => UserRole::User]);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/admin/overview');

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'ADMIN_PRIVILEGES_REQUIRED');
    }

    public function test_unauthenticated_user_cannot_access_admin_overview(): void
    {
        $response = $this->getJson('/api/v1/admin/overview');

        $response->assertStatus(401);
    }

    private function card(?User $agent, string $handle, array $extra = []): Profile
    {
        $user = User::factory()->create($extra + ['role' => UserRole::User, 'status' => UserStatus::Active, 'agent_id' => $agent?->id]);
        $profile = Profile::create(['user_id' => $user->id, 'username' => $handle, 'is_public' => true, 'version' => 1, 'template_id' => 'vcard']);
        if ($agent) {
            AgentCard::create([
                'agent_id' => $agent->id, 'customer_user_id' => $user->id, 'profile_id' => $profile->id,
                'card_name' => $handle, 'customer_name' => $handle, 'status' => 'active', 'revenue' => 300,
            ]);
        }

        return $profile;
    }

    public function test_overview_counts_only_customer_cards_that_are_live(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
        Profile::create(['user_id' => $admin->id, 'username' => 'the-admin', 'is_public' => true, 'version' => 1, 'template_id' => 'vcard']);
        $agent = User::factory()->create(['role' => UserRole::Agent, 'status' => UserStatus::Active]);
        Profile::create(['user_id' => $agent->id, 'username' => 'the-agent', 'is_public' => true, 'version' => 1, 'template_id' => 'vcard']);

        $this->card(null, 'direct-one');
        $this->card($agent, 'agent-one');
        $this->card(null, 'expired-one', ['expires_at' => now()->subDay()]);
        $this->card(null, 'suspended-one', ['status' => UserStatus::Suspended]);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/overview')->assertOk()
            ->assertJsonPath('data.metrics.users.total', 4)
            ->assertJsonPath('data.metrics.users.active', 3)
            ->assertJsonPath('data.metrics.profiles.total', 4)
            ->assertJsonPath('data.metrics.profiles.live', 2);
    }

    public function test_deleting_an_agent_moves_their_customers_to_admin_direct_cards(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
        $agent = User::factory()->create(['role' => UserRole::Agent, 'status' => UserStatus::Active]);
        $agentProfile = Profile::create(['user_id' => $agent->id, 'username' => 'agent-own', 'is_public' => true, 'version' => 1, 'template_id' => 'vcard']);
        $customer = $this->card($agent, 'kept-card');

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/admin/agents/{$agent->id}")->assertOk();

        // The customer's card stays live and is now one of the admin's direct cards.
        $this->assertNull($customer->user->fresh()->agent_id);
        $this->assertNotSoftDeleted($customer);
        $direct = collect($this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/users?made_by=admin')->assertOk()->json('data.items'))->pluck('id');
        $this->assertContains($customer->user_id, $direct->all());
        // The agent's own profile is removed with the account.
        $this->assertSoftDeleted($agentProfile);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/overview')->assertJsonPath('data.metrics.profiles.live', 1);
    }
}
