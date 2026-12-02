<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\InvoiceCreditService;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Manage Clients red-team fixes (2026-12-02) — each finding of the red-team run against
 * /api/admin/accounts, reproduced and then fixed.
 */
class ManageClientsRedTeamFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        Http::fake(['*' => Http::response(['success' => true], 200)]);
    }

    private function clientOn(string $slug, array $attrs = []): Account
    {
        $account = Account::factory()->create($attrs + ['account_type' => 'client']);
        $plan = Plan::where('slug', $slug)->firstOrFail();
        $invoice = new Invoice([
            'account_id' => $account->id, 'invoice_number' => 'INV-'.uniqid(), 'plan_key' => $slug, 'plan_label' => $plan->label,
            'amount' => $plan->price, 'tax_amount' => 0, 'total_amount' => $plan->price, 'currency' => 'INR',
            'payment_gateway' => 'manual', 'status' => 'pending',
        ]);
        $invoice->capturePlanTerms($plan)->save();
        app(InvoiceCreditService::class)->markPaidAndCreditQuota($invoice->id, 'pay_'.uniqid());

        return $account->fresh();
    }

    private function member(Account $account, string|array $roles, array $attrs = []): User
    {
        $user = User::factory()->create($attrs + ['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole($roles);

        return $user;
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['account_id' => null]);
        $user->assignRole('super_admin');

        return $user;
    }

    /** @return array{0: Account, 1: User, 2: Account} agent account, agent user, its sub-client */
    private function agentWithClient(): array
    {
        $agentAccount = Account::factory()->create(['account_type' => 'agent', 'company_name' => 'Agent Co']);
        $agent = $this->member($agentAccount, ['admin', 'agent']);
        $client = $this->clientOn('starter', ['agent_id' => $agentAccount->id]);

        return [$agentAccount, $agent, $client];
    }

    private function newClientPayload(string $planKey, string $email): array
    {
        return [
            'company_name' => 'New Co '.$planKey, 'admin_name' => 'Owner', 'admin_email' => $email, 'admin_password' => 'secret-pass-1', 'primary_phone' => '9800000000', 'admin_phone' => '9800000001',
            'module_assignment' => 'both', 'plan_key' => $planKey, 'payment_method' => 'cash', 'starts_at' => now()->toDateString(),
        ];
    }

    // ---------------------------------------------------------------- 1: hidden trial plan

    public function test_an_agent_cannot_provision_a_client_on_the_hidden_trial_plan(): void
    {
        [, $agent] = $this->agentWithClient();
        $this->assertTrue((bool) Plan::where('slug', Plan::TRIAL_SLUG)->value('is_active'), 'the trial plan must exist and be active for this test to mean anything');

        $this->actingAs($agent)->postJson('/api/admin/accounts', $this->newClientPayload(Plan::TRIAL_SLUG, 'trial@example.com'))
            ->assertStatus(422)->assertJsonValidationErrors('plan_key');
        $this->assertFalse(User::where('email', 'trial@example.com')->exists());

        // Control: the same request on a public plan still works.
        $this->actingAs($agent)->postJson('/api/admin/accounts', $this->newClientPayload('starter', 'starter@example.com'))
            ->assertCreated();
    }

    // ---------------------------------------------------------------- 2: Super Admin suspension lock

    public function test_an_agent_cannot_lift_a_suspension_the_super_admin_made(): void
    {
        [, $agent, $client] = $this->agentWithClient();

        $this->actingAs($this->superAdmin())->putJson("/api/admin/accounts/{$client->id}", ['status' => 'suspended'])->assertOk();
        $this->assertTrue($client->fresh()->suspended_by_super_admin);

        $this->actingAs($agent)->putJson("/api/admin/accounts/{$client->id}", ['status' => 'active'])->assertForbidden();
        $this->assertSame('suspended', $client->fresh()->status);

        // The edit form always resends the current status: an unchanged status is not a change.
        $this->actingAs($agent)->putJson("/api/admin/accounts/{$client->id}", ['status' => 'suspended', 'company_name' => 'Renamed Co'])->assertOk();
        $this->assertSame('Renamed Co', $client->fresh()->company_name);
    }

    public function test_the_lock_clears_when_the_super_admin_reactivates_and_agents_keep_their_own_suspend(): void
    {
        [, $agent, $client] = $this->agentWithClient();
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)->putJson("/api/admin/accounts/{$client->id}", ['status' => 'suspended'])->assertOk();
        $this->actingAs($superAdmin)->putJson("/api/admin/accounts/{$client->id}", ['status' => 'active'])->assertOk();
        $this->assertFalse($client->fresh()->suspended_by_super_admin);

        $this->actingAs($agent)->putJson("/api/admin/accounts/{$client->id}", ['status' => 'suspended'])->assertOk();
        $this->assertFalse($client->fresh()->suspended_by_super_admin);
        $this->actingAs($agent)->putJson("/api/admin/accounts/{$client->id}", ['status' => 'active'])->assertOk();
        $this->assertSame('active', $client->fresh()->status);
    }

    public function test_a_super_admin_lock_also_ends_when_another_path_reactivates_the_account(): void
    {
        [, , $client] = $this->agentWithClient();
        $client->forceFill(['status' => 'suspended', 'suspended_by_super_admin' => true])->save();

        $client->forceFill(['status' => 'active'])->save();

        $this->assertFalse($client->fresh()->suspended_by_super_admin);
    }

    // ---------------------------------------------------------------- 3: suspended agent cascades

    public function test_a_suspended_agents_sub_clients_are_stopped(): void
    {
        [$agentAccount, , $client] = $this->agentWithClient();
        $user = $this->member($client, 'admin', ['password' => 'secret-pass-1']);
        $token = $user->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/auth/me')->assertOk();

        $agentAccount->forceFill(['status' => 'suspended'])->save();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'secret-pass-1', 'force' => true])
            ->assertForbidden()->assertJsonPath('error_code', 'CLIENT_ACCOUNT_SUSPENDED');

        $agentAccount->forceFill(['status' => 'active'])->save();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/auth/me')->assertOk();
    }

    public function test_an_expired_agent_does_not_stop_its_sub_clients(): void
    {
        [$agentAccount, , $client] = $this->agentWithClient();
        $token = $this->member($client, 'admin')->createToken('t')->plainTextToken;

        $agentAccount->forceFill(['status' => 'expired'])->save();

        $this->withToken($token)->getJson('/api/auth/me')->assertOk();
    }

    // ---------------------------------------------------------------- 4: bad input is a 4xx, never a 500

    public function test_bad_list_and_id_input_is_rejected_without_a_server_error(): void
    {
        $superAdmin = $this->superAdmin();
        $this->clientOn('starter');

        $this->actingAs($superAdmin)->getJson('/api/admin/accounts?per_page=-5')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($superAdmin)->getJson('/api/admin/accounts?search[]=a')->assertStatus(422);
        $this->actingAs($superAdmin)->getJson('/api/admin/accounts?status[]=x')->assertStatus(422);
        $this->actingAs($superAdmin)->getJson('/api/admin/accounts?from=not-a-date')->assertStatus(422);

        $this->actingAs($superAdmin)->getJson('/api/admin/accounts/abc')->assertNotFound();
        $this->actingAs($superAdmin)->getJson('/api/admin/accounts/99999999999999999999')->assertNotFound();
        $this->actingAs($superAdmin)->putJson('/api/admin/accounts/99999999999999999999', ['company_name' => 'x'])->assertNotFound();
        $this->actingAs($superAdmin)->getJson('/api/admin/accounts/99999999999999999999/credits')->assertNotFound();
        $this->actingAs($superAdmin)->getJson('/api/admin/accounts/999999999')->assertNotFound();
    }

    // ---------------------------------------------------------------- 5: rate limit

    public function test_the_admin_api_is_rate_limited_per_user(): void
    {
        config(['security.admin_api_per_minute' => 3]);
        $superAdmin = $this->superAdmin();

        foreach (range(1, 3) as $i) {
            $this->actingAs($superAdmin)->getJson('/api/admin/accounts/plan-options')->assertOk();
        }
        $this->actingAs($superAdmin)->getJson('/api/admin/accounts/plan-options')->assertStatus(429);

        // Another admin user has its own budget.
        $this->actingAs($this->superAdmin())->getJson('/api/admin/accounts/plan-options')->assertOk();
    }
}
