<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2026-12-02 (owner: the "Expiring in 7 days" list "takes time" with 2,856 clients): the list is one page at a time,
 * sorted by renewal date in the database, searchable by name, and still only lists clients due in the next 7 days.
 */
class ExpiringSoonPaginationTest extends TestCase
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

    private function due(string $name, int $days): Account
    {
        $acc = Account::factory()->create(['company_name' => $name]);
        Subscription::factory()->for($acc)->create(['starts_at' => now()->subDays(20), 'expires_at' => now()->addDays($days)->addHour()]);

        return $acc;
    }

    public function test_it_pages_sorts_by_renewal_date_and_searches(): void
    {
        foreach (range(1, 30) as $i) {
            $this->due("Client {$i}", 1 + ($i % 6));
        }
        $this->due('Acme Traders', 2);
        $later = Account::factory()->create(['company_name' => 'Renews later']);
        Subscription::factory()->for($later)->create(); // 30 days away: not listed

        $first = $this->actingAs($this->super)->getJson('/api/admin/accounts/expiring-soon?per_page=10')->assertOk();
        $this->assertSame(31, $first->json('total'));
        $this->assertSame(4, $first->json('last_page'));
        $this->assertCount(10, $first->json('data'));
        $days = collect($first->json('data'))->pluck('days_remaining')->all();
        $this->assertSame($days, collect($days)->sort()->values()->all(), 'page 1 is sorted by renewal date');

        $last = $this->getJson('/api/admin/accounts/expiring-soon?per_page=10&page=4')->assertOk();
        $this->assertCount(1, $last->json('data'));
        $this->assertSame(6, $last->json('data.0.days_remaining'));

        $all = collect(range(1, 4))->flatMap(fn ($p) => $this->getJson("/api/admin/accounts/expiring-soon?per_page=10&page={$p}")->json('data'));
        $this->assertCount(31, $all->pluck('account_id')->unique(), 'every client appears once across the pages');
        $this->assertNotContains('Renews later', $all->pluck('company_name'));

        $search = $this->getJson('/api/admin/accounts/expiring-soon?search=acme')->assertOk();
        $this->assertSame(['Acme Traders'], collect($search->json('data'))->pluck('company_name')->all());

        $this->getJson('/api/admin/accounts/expiring-soon?per_page=500')->assertStatus(422);
    }
}
