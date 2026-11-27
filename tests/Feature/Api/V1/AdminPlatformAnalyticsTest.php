<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AgentCard;
use App\Models\AnalyticsDailyMetric;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Admin Analytics: cards split by who made them, money, status and visitors. */
class AdminPlatformAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private function customer(?User $partner, string $handle, array $extra = []): Profile
    {
        $user = User::factory()->create(['role' => UserRole::User, 'status' => UserStatus::Active, 'agent_id' => $partner?->id] + $extra);
        $profile = Profile::create(['user_id' => $user->id, 'username' => $handle, 'is_public' => true, 'version' => 1, 'template_id' => 'vcard']);
        if ($partner) {
            AgentCard::create([
                'agent_id' => $partner->id, 'customer_user_id' => $user->id, 'profile_id' => $profile->id,
                'card_name' => $handle, 'customer_name' => $handle, 'status' => 'active', 'revenue' => 300,
            ]);
        }

        return $profile;
    }

    public function test_platform_numbers(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
        $agent = User::factory()->create(['role' => UserRole::Agent, 'status' => UserStatus::Active]);
        $franchise = User::factory()->create(['role' => UserRole::Franchise, 'status' => UserStatus::Active]);

        $own = $this->customer(null, 'own-card');
        $this->customer(null, 'old-card', ['expires_at' => now()->subDay()]);
        $this->customer($agent, 'agent-card');
        $this->customer($franchise, 'fr-card-1');
        $this->customer($franchise, 'fr-card-2');
        AnalyticsDailyMetric::create(['profile_id' => $own->id, 'block_id' => '', 'date' => now()->toDateString(), 'event_type' => 'profile_view', 'total_count' => 9, 'unique_count' => 9]);
        AnalyticsDailyMetric::create(['profile_id' => $own->id, 'block_id' => '', 'date' => now()->toDateString(), 'event_type' => 'whatsapp_click', 'total_count' => 3, 'unique_count' => 3]);

        $res = $this->actingAs($admin, 'web')
            ->withHeader('Referer', 'http://'.trim(config('sanctum.stateful')[0]).'/admin/analytics')
            ->getJson('/api/v1/admin/analytics/platform?days=30')
            ->assertOk();

        $res->assertJsonPath('data.totals.cards', 5)
            ->assertJsonPath('data.by_source.admin', 2)
            ->assertJsonPath('data.by_source.agents', 1)
            ->assertJsonPath('data.by_source.franchises', 2)
            ->assertJsonPath('data.status.expired', 1)
            ->assertJsonPath('data.status.live', 4)
            ->assertJsonPath('data.totals.views', 9)
            ->assertJsonPath('data.totals.taps', 3)
            ->assertJsonPath('data.top_cards.0.username', 'own-card')
            ->assertJsonCount(12, 'data.cards_monthly')
            ->assertJsonCount(30, 'data.daily');
        $thisMonth = collect($res->json('data.cards_monthly'))->last();
        $this->assertSame([2, 1, 2], [$thisMonth['admin'], $thisMonth['agents'], $thisMonth['franchises']]);
        $money = collect($res->json('data.money_monthly'))->last();
        $this->assertEquals([300, 600], [$money['agents'], $money['franchises']]);

        // Not for non-admins.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($agent, 'web')->getJson('/api/v1/admin/analytics/platform')->assertForbidden();
    }
}
