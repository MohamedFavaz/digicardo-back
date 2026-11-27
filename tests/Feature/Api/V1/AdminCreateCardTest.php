<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Models\ValidityPlan;
use App\Services\ValidityPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Admin "Create card": customer + address + design + plan in one go. */
class AdminCreateCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_creates_a_card_with_design_phone_and_plan(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'status' => UserStatus::Active]);
        app(ValidityPlanService::class)->ensureDefaults();
        $year = ValidityPlan::where('months', 12)->firstOrFail();
        $req = fn () => $this->actingAs($admin, 'web')->withHeader('Referer', 'http://'.trim(config('sanctum.stateful')[0]).'/admin/cards/create');

        $res = $req()->postJson('/api/v1/admin/users', [
            'name' => 'Malabar Bakes',
            'email' => 'malabar@shop.test',
            'username' => 'malabar-bakes',
            'mobile' => '+91 98470 00001',
            'template_id' => 'showcase',
            'validity_plan_id' => $year->id,
        ])->assertCreated();

        $res->assertJsonPath('data.user.username', 'malabar-bakes')
            ->assertJsonPath('data.user.validity_label', $year->name);
        $this->assertNotEmpty($res->json('data.credentials.plain_password'));
        $user = User::where('email', 'malabar@shop.test')->firstOrFail();
        $this->assertSame('+91 98470 00001', $user->mobile);
        $this->assertSame('showcase', $user->profile->template_id);
        $this->assertNull($user->agent_id);

        // Unknown designs are refused; no design = Classic.
        $req()->postJson('/api/v1/admin/users', [
            'name' => 'Bad', 'email' => 'bad@shop.test', 'username' => 'bad-design', 'template_id' => '<script>',
        ])->assertUnprocessable();
        $req()->postJson('/api/v1/admin/users', ['name' => 'Plain', 'email' => 'plain@shop.test', 'username' => 'plain-card'])->assertCreated();
        $this->assertSame('vcard', User::where('email', 'plain@shop.test')->first()->profile->template_id);
    }
}
