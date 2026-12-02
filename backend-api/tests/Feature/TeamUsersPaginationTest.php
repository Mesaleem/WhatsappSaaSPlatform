<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2026-12-02 (owner: "where pages take time, add pagination"): GET /api/team/users with ?page / ?per_page filters
 * and pages on the server. Without them it still returns the full list (other callers).
 */
class TeamUsersPaginationTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->super = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $this->super->assignRole('super_admin');
    }

    public function test_super_admin_roster_is_paged_and_filtered_on_the_server(): void
    {
        $a = Account::factory()->create(['company_name' => 'Alpha']);
        $b = Account::factory()->create(['company_name' => 'Beta']);
        foreach (range(1, 22) as $i) {
            User::factory()->create(['account_id' => $a->id, 'name' => sprintf('Alpha user %02d', $i), 'is_active' => $i % 2 === 0])->assignRole('user');
        }
        User::factory()->create(['account_id' => $b->id, 'name' => 'Bella Admin', 'email' => 'bella@beta.test'])->assignRole('admin');

        $first = $this->actingAs($this->super)->getJson('/api/team/users?page=1&per_page=10')->assertOk();
        $first->assertJsonPath('scope', 'global')->assertJsonPath('total', 23)->assertJsonPath('last_page', 3);
        $this->assertCount(10, $first->json('data'));
        $this->assertSame('Alpha', $first->json('data.0.account.company_name'));

        $ids = collect(range(1, 3))->flatMap(fn ($p) => $this->getJson("/api/team/users?page={$p}&per_page=10")->json('data'))->pluck('id');
        $this->assertCount(23, $ids->unique());

        $this->getJson('/api/team/users?page=1&per_page=10&search=bella%40beta')->assertJsonPath('total', 1)->assertJsonPath('data.0.name', 'Bella Admin');
        $this->getJson('/api/team/users?page=1&per_page=10&role=admin')->assertJsonPath('total', 1);
        $this->getJson("/api/team/users?page=1&per_page=10&client_id={$b->id}")->assertJsonPath('total', 1);
        $this->getJson('/api/team/users?page=1&per_page=10&status=inactive')->assertJsonPath('total', 11);
        $this->getJson('/api/team/users?page=1&per_page=10&from=2000-01-01&to=2000-01-02')->assertJsonPath('total', 0);
        $this->getJson('/api/team/users?page=1&per_page=500')->assertStatus(422);

        // The old unpaged answer is unchanged.
        $this->getJson('/api/team/users')->assertOk()->assertJsonPath('scope', 'global')->assertJsonCount(23, 'data');
    }

    public function test_a_client_admin_pages_only_its_own_team_and_gets_its_headcount(): void
    {
        $acc = Account::factory()->create();
        $admin = User::factory()->create(['account_id' => $acc->id, 'is_active' => true]);
        $admin->assignRole('admin');
        User::factory()->count(4)->create(['account_id' => $acc->id]);
        User::factory()->count(3)->create(['account_id' => Account::factory()->create()->id]);

        $res = $this->actingAs($admin)->getJson('/api/team/users?page=1&per_page=2')->assertOk();
        $res->assertJsonPath('scope', 'account')->assertJsonPath('total', 5)->assertJsonPath('account_total', 5);
        $this->assertCount(2, $res->json('data'));
        $this->assertSame([$acc->id], collect($res->json('data'))->pluck('account_id')->unique()->values()->all());
    }
}
