<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AgentCommission;
use App\Models\ContactMessage;
use App\Models\CrmLead;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET /api/dashboard/overview — role- and plan-aware dashboard widgets. */
class DashboardOverviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['account_id' => null]);
        $user->assignRole('super_admin');

        return $user;
    }

    private function agent(): User
    {
        $account = Account::factory()->create(['company_name' => 'Agent Co', 'account_type' => 'agent', 'agent_id' => null]);
        Subscription::factory()->for($account)->create(['engine_type' => 'qr']);
        $user = User::factory()->create(['account_id' => $account->id]);
        $user->assignRole('admin');
        $user->assignRole('agent');

        return $user;
    }

    /** A client created the real way, on a plan (invoice + entitlements). */
    private function clientOnPlan(User $creator, string $plan, string $email): Account
    {
        $id = $this->actingAs($creator)->postJson('/api/admin/accounts', [
            'company_name' => "Client {$plan}", 'admin_name' => 'Owner', 'admin_email' => $email,
            'admin_password' => 'secret-pass', 'primary_phone' => '9800000000', 'admin_phone' => '9800000001', 'module_assignment' => 'both', 'plan_key' => $plan, 'payment_method' => 'cash',
        ])->assertCreated()->json('id');

        return Account::findOrFail($id);
    }

    private function ownerOf(Account $account): User
    {
        return User::where('account_id', $account->id)->firstOrFail();
    }

    public function test_super_admin_sees_attention_items_and_clients_per_plan(): void
    {
        $admin = $this->superAdmin();
        $this->clientOnPlan($admin, 'starter', 'a@x.test');
        $this->clientOnPlan($admin, 'growth', 'b@x.test');
        ContactMessage::create(['name' => 'R', 'email' => 'r@x.test', 'message' => 'Hi']);

        $res = $this->actingAs($admin)->getJson('/api/dashboard/overview')->assertOk()
            ->assertJsonPath('scope', 'platform')
            ->assertJsonPath('platform.attention.contact_messages', 1)
            ->assertJsonPath('platform.attention.pending_invoices', 0);

        // 2026-12-02 (owner): only the plans on offer are listed; a client still on a retired plan (Growth here)
        // shows under "Old plans" until it renews.
        $split = collect($res->json('platform.plan_split'))->pluck('clients', 'plan_key');
        $this->assertSame(['starter', 'education', 'meta_ads_crm', 'custom', 'trial', 'retired', null], collect($res->json('platform.plan_split'))->pluck('plan_key')->all());
        $this->assertSame(1, $split['starter']);
        $this->assertSame(0, $split['education']);
        $this->assertSame(1, $split['retired']);
        $this->assertArrayNotHasKey('business', $split->all());
    }

    public function test_a_client_only_gets_the_widgets_its_plan_includes(): void
    {
        $admin = $this->superAdmin();
        $starter = $this->clientOnPlan($admin, 'starter', 's@x.test');
        $growth = $this->clientOnPlan($admin, 'growth', 'g@x.test');
        CrmLead::factory()->create(['account_id' => $growth->id, 'status' => CrmLead::STATUS_NEW]);

        $this->actingAs($this->ownerOf($starter))->getJson('/api/dashboard/overview')->assertOk()
            ->assertJsonPath('scope', 'tenant')
            ->assertJsonPath('tenant.plan.key', 'starter')
            ->assertJsonPath('tenant.capabilities.crm', false)
            ->assertJsonMissingPath('tenant.crm')
            ->assertJsonMissingPath('tenant.journeys')
            ->assertJsonMissingPath('tenant.ads');

        $this->actingAs($this->ownerOf($growth))->getJson('/api/dashboard/overview')->assertOk()
            ->assertJsonPath('tenant.plan.key', 'growth')
            ->assertJsonPath('tenant.crm.total', 1)
            ->assertJsonPath('tenant.crm.new', 1)
            ->assertJsonPath('tenant.journeys.active', 0)
            // The seeded Growth plan has a 2,500 quota (live DBs are moved to unlimited by migration).
            ->assertJsonPath('tenant.subscription.billing_model', 'flat_quota')
            ->assertJsonPath('tenant.subscription.messages_left', 2500)
            ->assertJsonMissingPath('tenant.ads'); // Growth does not include Ads
    }

    /** 2026-12-02 - the Education plan's dashboard: students, today's attendance, fees owed, enquiries. */
    public function test_an_education_client_gets_the_school_widgets(): void
    {
        $admin = $this->superAdmin();
        $school = $this->clientOnPlan($admin, 'education', 'e@x.test');
        \App\Models\AccountIndustry::firstOrCreate(['account_id' => $school->id], ['industry' => 'education', 'subtype' => 'coaching']);
        $owner = $this->ownerOf($school);
        $base = '/api/industry/education';

        $batch = app(\App\Services\Education\EducationGroupService::class)->create($school, ['name' => 'Class 10 A']);
        $students = collect(['919800000001', '919800000002'])->map(fn ($phone, $i) => app(\App\Services\Education\EducationStudentService::class)->create($school, [
            'name' => "Student {$i}", 'phone_number' => $phone, 'group_ids' => [$batch->id],
        ]));
        $this->actingAs($owner)->putJson("{$base}/groups/{$batch->id}/attendance", ['date' => now()->toDateString(), 'records' => [
            ['student_id' => $students[0]->id, 'status' => 'present'], ['student_id' => $students[1]->id, 'status' => 'absent'],
        ]])->assertOk();

        $item = $this->actingAs($owner)->postJson("{$base}/fee-items", ['name' => 'Tuition', 'amount' => '5000'])->assertCreated()->json('data.id');
        $late = $this->actingAs($owner)->postJson("{$base}/students/{$students[0]->id}/fees", ['charge_item_id' => $item, 'due_date' => now()->subDays(3)->toDateString()])->assertCreated()->json('data.id');
        $this->actingAs($owner)->postJson("{$base}/students/{$students[1]->id}/fees", ['charge_item_id' => $item, 'due_date' => now()->addDays(10)->toDateString()])->assertCreated();
        $this->actingAs($owner)->postJson("{$base}/students/{$students[0]->id}/fees/{$late}/payments", ['amount' => '1000', 'payment_method' => 'cash'])->assertCreated();

        $res = $this->actingAs($owner)->getJson('/api/dashboard/overview')->assertOk()
            ->assertJsonPath('tenant.plan.key', 'education')
            ->assertJsonPath('tenant.education.students_active', 2)
            ->assertJsonPath('tenant.education.batches', 1)
            ->assertJsonPath('tenant.education.attendance_today.marked', 2)
            ->assertJsonPath('tenant.education.attendance_today.present', 1)
            ->assertJsonPath('tenant.education.fees.overdue_count', 1)
            ->assertJsonMissingPath('tenant.crm')
            ->assertJsonMissingPath('tenant.ads');
        $this->assertEquals(50, $res->json('tenant.education.attendance_today.rate'));
        $this->assertEquals(9000, $res->json('tenant.education.fees.outstanding'));
        $this->assertEquals(4000, $res->json('tenant.education.fees.overdue'));
        $this->assertEquals(1000, $res->json('tenant.education.fees.collected_month'));

        // A plan without Education gets no school block.
        $starter = $this->clientOnPlan($admin, 'starter', 's@x.test');
        $this->actingAs($this->ownerOf($starter))->getJson('/api/dashboard/overview')->assertOk()->assertJsonMissingPath('tenant.education');
    }

    public function test_super_admin_viewing_a_selected_client_gets_that_clients_widgets(): void
    {
        $admin = $this->superAdmin();
        $growth = $this->clientOnPlan($admin, 'growth', 'g@x.test');

        $this->actingAs($admin)->getJson("/api/dashboard/overview?account_id={$growth->id}")->assertOk()
            ->assertJsonPath('scope', 'tenant')
            ->assertJsonPath('tenant.account_id', $growth->id)
            ->assertJsonPath('tenant.capabilities.crm', true);
    }

    public function test_an_agent_sees_its_clients_and_commission_but_not_other_agents_clients(): void
    {
        $agent = $this->agent();
        $client = $this->clientOnPlan($agent, 'starter', 'c@x.test');
        $client->currentSubscription->update(['expires_at' => now()->addDays(3)]);

        $res = $this->actingAs($agent)->getJson('/api/dashboard/overview')->assertOk()
            ->assertJsonPath('agent.clients_total', 1)
            ->assertJsonPath('agent.clients_active', 1)
            ->assertJsonPath('agent.expiring.0.account_id', $client->id);
        $this->assertEquals(
            round((float) AgentCommission::where('agent_account_id', $agent->account_id)->sum('amount'), 2),
            $res->json('agent.commission_total'),
        );

        $other = $this->clientOnPlan($this->superAdmin(), 'starter', 'o@x.test');
        $this->actingAs($agent)->getJson("/api/dashboard/overview?account_id={$other->id}")->assertNotFound();
    }
}
