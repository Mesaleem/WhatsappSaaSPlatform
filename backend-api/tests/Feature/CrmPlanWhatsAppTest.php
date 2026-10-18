<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\InvoiceCreditService;
use App\Services\Crm\Sales\CrmDeliveryService;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The CRM plan with WhatsApp (owner request 2026-10-17): ₹999 on the QR engine, unlimited,
 * WhatsApp only to send from the CRM (documents, receipts, reminders) and to connect the
 * number; no general sending tools; native groups as a paid add-on.
 */
class CrmPlanWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    private function crmClient(): Account
    {
        $account = Account::factory()->create(['account_type' => 'client']);
        $plan = Plan::where('slug', 'crm')->firstOrFail();
        $invoice = new Invoice([
            'account_id' => $account->id, 'invoice_number' => 'INV-'.uniqid(), 'plan_key' => 'crm', 'plan_label' => $plan->label,
            'amount' => $plan->price, 'tax_amount' => 0, 'total_amount' => $plan->price, 'currency' => 'INR',
            'payment_gateway' => 'manual', 'status' => 'pending',
        ]);
        $invoice->capturePlanTerms($plan)->save();
        app(InvoiceCreditService::class)->markPaidAndCreditQuota($invoice->id, 'pay_'.uniqid());

        return $account->fresh();
    }

    private function admin(Account $account): User
    {
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('admin');

        return $user;
    }

    public function test_the_crm_plan_is_999_on_the_qr_engine_with_unlimited_messages(): void
    {
        $plan = Plan::where('slug', 'crm')->firstOrFail();
        $this->assertSame(999.0, (float) $plan->price);
        $this->assertSame('qr', $plan->engine_type);
        $this->assertSame('unlimited', $plan->billing_model);

        $subscription = $this->crmClient()->currentSubscription;
        $this->assertSame('qr', $subscription->engine_type);
        $this->assertSame('unlimited', $subscription->billing_model);
    }

    public function test_the_crm_plan_connects_whatsapp_and_sends_from_the_crm_only(): void
    {
        $client = $this->crmClient();
        $modules = $client->effectiveModules();

        foreach (['lead_crm', 'whatsapp_setup', 'developer_api', 'team_management'] as $kept) {
            $this->assertContains($kept, $modules, "CRM plan has {$kept}");
        }
        foreach (['send_alert', 'templates', 'message_logs', 'chatbot', 'social_inbox'] as $gone) {
            $this->assertNotContains($gone, $modules, "CRM plan must not have {$gone}");
        }

        $this->assertTrue(CrmDeliveryService::canUseWhatsApp($client->id), 'documents, receipts and reminders go out on WhatsApp');

        $owner = $this->admin($client);
        $this->actingAs($owner)->getJson('/api/whatsapp/status')->assertOk();
        $this->actingAs($owner)->getJson('/api/whatsapp/inbox/threads')->assertForbidden();
    }

    public function test_native_whatsapp_groups_are_a_paid_add_on_on_the_crm_plan(): void
    {
        $owner = $this->admin($this->crmClient());

        $this->actingAs($owner)->postJson('/api/module-addons/request', ['module' => 'whatsapp_groups', 'units' => 1])->assertCreated();
    }

    public function test_the_migration_sets_the_crm_card_on_a_saved_pricing_page(): void
    {
        DB::table('site_contents')->insert([
            'key' => 'pricing',
            'value' => json_encode(['plan_features' => [['plan' => 'starter', 'features' => ['Unlimited WhatsApp messages']]]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_10_17_110000_crm_plan_with_whatsapp.php');
        $migration->up();
        $migration->up(); // twice: still one CRM entry

        $saved = json_decode(DB::table('site_contents')->where('key', 'pricing')->value('value'), true);
        $crm = array_values(array_filter($saved['plan_features'], fn ($e) => $e['plan'] === 'crm'));
        $this->assertCount(1, $crm);
        $this->assertContains('Send quotations, invoices and receipts on WhatsApp — unlimited', $crm[0]['features']);
        $this->assertSame('starter', $saved['plan_features'][0]['plan'], 'other plans are untouched');
    }
}
