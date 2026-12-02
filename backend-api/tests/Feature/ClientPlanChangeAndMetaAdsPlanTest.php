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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Owner requests 2026-12-02: (1) a Meta Ads plan (ads + CRM, no WhatsApp messaging);
 * (2) Edit Client can put an existing client on a plan (POST /api/admin/accounts/{id}/change-plan).
 */
class ClientPlanChangeAndMetaAdsPlanTest extends TestCase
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

    private function member(Account $account, string|array $roles): User
    {
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole($roles);

        return $user;
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['account_id' => null]);
        $user->assignRole('super_admin');

        return $user;
    }

    private function capabilitySlugs(Plan $plan): array
    {
        return $plan->capabilities()->pluck('slug')->sort()->values()->all();
    }

    // ---------------------------------------------------------------- Meta Ads plan

    public function test_the_ads_and_crm_plan_is_a_public_qr_plan_with_ads_crm_and_social(): void
    {
        $plan = Plan::where('slug', 'meta_ads_crm')->firstOrFail();

        $this->assertSame('Ads + CRM', $plan->label);
        $this->assertEquals(1499.00, (float) $plan->price);
        $this->assertSame(30, (int) $plan->duration_days);
        $this->assertSame('qr', $plan->engine_type);
        $this->assertTrue((bool) $plan->is_active);
        $this->assertTrue((bool) $plan->is_public);
        $this->assertSame(['ads', 'crm', 'social'], $this->capabilitySlugs($plan));
    }

    public function test_the_meta_whatsapp_plans_are_hidden_but_the_super_admin_can_still_give_one(): void
    {
        $public = app(\App\Services\Billing\PlanRepository::class)->purchasable()->pluck('slug')->all();
        foreach (['meta_growth', 'meta_pro'] as $slug) {
            $this->assertNotContains($slug, $public);
            $this->assertTrue((bool) Plan::where('slug', $slug)->value('is_active'), "{$slug} stays active for renewals");
        }

        $client = $this->clientOn('starter');
        $this->actingAs($this->superAdmin())->postJson("/api/admin/accounts/{$client->id}/change-plan", [
            'plan_key' => 'meta_pro', 'payment_method' => 'cash',
        ])->assertOk();
    }

    public function test_a_meta_ads_client_gets_ads_and_crm_but_no_whatsapp_messaging(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        $modules = $account->effectiveModules();

        $this->assertContains('meta_ads', $modules);
        $this->assertContains('lead_crm', $modules);
        $this->assertNotContains('send_alert', $modules);
        $this->assertNotContains('chatbot', $modules);

        $admin = $this->member($account, 'admin');
        $this->actingAs($admin)->getJson('/api/crm/leads')->assertOk();
        $this->actingAs($admin)->getJson('/api/alerts/message-templates')->assertForbidden();
    }

    // ---------------------------------------------------------------- change plan from Edit Client

    public function test_the_super_admin_moves_an_existing_client_onto_another_plan(): void
    {
        $account = $this->clientOn('starter');

        $this->actingAs($this->superAdmin())->postJson("/api/admin/accounts/{$account->id}/change-plan", [
            'plan_key' => 'meta_ads_crm', 'payment_method' => 'upi', 'transaction_id' => 'UPI-CHANGE-1', 'plan_total' => 1000,
        ])->assertOk()->assertJsonPath('plan_key', 'meta_ads_crm');

        $invoice = Invoice::where('account_id', $account->id)->latest('id')->first();
        $this->assertSame('meta_ads_crm', $invoice->plan_key);
        $this->assertTrue($invoice->isPaid());
        $this->assertEquals(1000.0, (float) $invoice->total_amount);
        $this->assertSame('qr', $account->fresh()->currentSubscription->engine_type);
        $this->assertContains('meta_ads', $account->fresh()->effectiveModules());
    }

    public function test_an_agent_changes_only_its_own_clients_plan_at_the_plan_price(): void
    {
        $agentAccount = Account::factory()->create(['account_type' => 'agent']);
        $agent = $this->member($agentAccount, ['admin', 'agent']);
        $own = $this->clientOn('starter', ['agent_id' => $agentAccount->id]);
        $foreign = $this->clientOn('starter');

        $this->actingAs($agent)->postJson("/api/admin/accounts/{$foreign->id}/change-plan", [
            'plan_key' => 'crm', 'payment_method' => 'cash',
        ])->assertNotFound();

        $this->actingAs($agent)->postJson("/api/admin/accounts/{$own->id}/change-plan", [
            'plan_key' => Plan::TRIAL_SLUG, 'payment_method' => 'cash',
        ])->assertStatus(422)->assertJsonValidationErrors('plan_key');

        $this->actingAs($agent)->postJson("/api/admin/accounts/{$own->id}/change-plan", [
            'plan_key' => 'crm', 'payment_method' => 'cash', 'plan_total' => 0,
        ])->assertOk();

        $crm = Plan::where('slug', 'crm')->first();
        $total = (float) Invoice::where('account_id', $own->id)->latest('id')->value('total_amount');
        $this->assertGreaterThanOrEqual((float) $crm->price, $total, 'an agent cannot give a plan away for 0');
    }

    public function test_a_new_plan_renews_an_expired_client_but_not_a_suspended_one(): void
    {
        $superAdmin = $this->superAdmin();
        $expired = $this->clientOn('starter');
        $expired->forceFill(['status' => 'expired'])->save();

        $this->actingAs($superAdmin)->postJson("/api/admin/accounts/{$expired->id}/change-plan", [
            'plan_key' => 'meta_ads_crm', 'payment_method' => 'cash',
        ])->assertOk();

        $this->assertSame('active', $expired->fresh()->status);
        $this->assertContains('meta_ads', $expired->fresh()->effectiveModules(), 'the paid plan must switch its features on');

        $suspended = $this->clientOn('starter');
        $suspended->forceFill(['status' => 'suspended'])->save();
        $this->actingAs($superAdmin)->postJson("/api/admin/accounts/{$suspended->id}/change-plan", [
            'plan_key' => 'meta_ads_crm', 'payment_method' => 'cash',
        ])->assertStatus(422);
        $this->assertSame(1, Invoice::where('account_id', $suspended->id)->count(), 'no invoice for a refused change');
    }

    public function test_a_plan_change_is_refused_for_an_agent_account_and_for_a_client_admin(): void
    {
        $agentAccount = Account::factory()->create(['account_type' => 'agent']);
        $this->actingAs($this->superAdmin())->postJson("/api/admin/accounts/{$agentAccount->id}/change-plan", [
            'plan_key' => 'crm', 'payment_method' => 'cash',
        ])->assertStatus(422);

        $client = $this->clientOn('starter');
        $this->actingAs($this->member($client, 'admin'))->postJson("/api/admin/accounts/{$client->id}/change-plan", [
            'plan_key' => 'crm', 'payment_method' => 'cash',
        ])->assertForbidden();
    }
}
