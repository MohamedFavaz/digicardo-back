<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AgentCard;
use App\Models\AgentTransaction;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin Direct Cards can be converted into an agent or franchise: a new partner login is created
 * and the card becomes that partner's first card (one credit), optionally booked as a sale.
 */
class AdminCardConversionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
    }

    private function directCard(string $username = 'directcard'): User
    {
        $user = User::factory()->create(['role' => UserRole::User, 'status' => UserStatus::Active, 'name' => 'Direct Owner']);
        Profile::create([
            'user_id' => $user->id,
            'username' => $username,
            'display_name' => 'Direct Owner',
            'template_id' => 'botanical',
            'theme_tokens' => \App\Services\TemplateService::APPROVED_TEMPLATES['botanical']['default_theme'],
            'is_public' => true,
        ]);

        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'type' => 'agent',
            'name' => 'Direct Owner',
            'email' => 'partner@test.dev',
            'password' => 'Password123!',
            'card_limit' => 5,
            'card_price' => 500,
            'agent_commission' => 200,
        ], $overrides);
    }

    public function test_converts_to_agent_with_sale_recorded(): void
    {
        $admin = $this->admin();
        $customer = $this->directCard();

        $res = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/users/{$customer->id}/convert", $this->payload([
            'record_sale' => true,
            'sale_amount' => 600,
            'sale_commission' => 150,
        ]))->assertOk();

        $partner = User::findOrFail($res->json('data.partner.id'));
        $this->assertSame(UserRole::Agent, $partner->role);
        $this->assertSame($partner->id, $customer->fresh()->agent_id);
        $this->assertSame(1, $partner->agentQuota->cards_used);

        $card = AgentCard::where('customer_user_id', $customer->id)->firstOrFail();
        $this->assertSame($partner->id, $card->agent_id);
        $this->assertEquals(600, $card->revenue);
        $this->assertEquals(150, $card->agent_commission);
        $this->assertEquals(450, $card->admin_profit);
        $this->assertSame(1, AgentTransaction::where('agent_card_id', $card->id)->count());

        // It is no longer listed as an Admin Direct Card.
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/users?made_by=admin')
            ->assertOk()->assertJsonMissing(['id' => $customer->id]);
    }

    public function test_converts_to_franchise_without_sale(): void
    {
        $admin = $this->admin();
        $customer = $this->directCard();

        $res = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/users/{$customer->id}/convert", $this->payload([
            'type' => 'franchise',
            'agent_commission' => 0,
        ]))->assertOk();

        $partner = User::findOrFail($res->json('data.partner.id'));
        $this->assertSame(UserRole::Franchise, $partner->role);
        $card = AgentCard::where('customer_user_id', $customer->id)->firstOrFail();
        $this->assertEquals(0, $card->revenue);
        $this->assertSame($partner->id, $card->created_by_id);
        $this->assertSame(0, AgentTransaction::where('agent_card_id', $card->id)->count());
    }

    public function test_cannot_convert_a_card_that_already_belongs_to_a_partner(): void
    {
        $admin = $this->admin();
        $customer = $this->directCard();
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/users/{$customer->id}/convert", $this->payload())->assertOk();

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/users/{$customer->id}/convert", $this->payload(['email' => 'other@test.dev']))
            ->assertStatus(422);
    }

    public function test_commission_cannot_exceed_sale(): void
    {
        $admin = $this->admin();
        $customer = $this->directCard();

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/users/{$customer->id}/convert", $this->payload([
            'record_sale' => true, 'sale_amount' => 100, 'sale_commission' => 200,
        ]))->assertStatus(422);
        $this->assertNull($customer->fresh()->agent_id);
        $this->assertSame(0, User::where('email', 'partner@test.dev')->count());
    }
}
