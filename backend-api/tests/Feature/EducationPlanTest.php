<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountIndustry;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\InvoiceCreditService;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Education plan (2026-10-19): a tuition class buys it and gets only the education features —
 * set up at once, with no Super Admin step — plus fees and its WhatsApp groups, on the QR engine.
 */
class EducationPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    private function clientOn(string $slug): Account
    {
        $account = Account::factory()->create(['account_type' => 'client']);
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

    private function admin(Account $account): User
    {
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('admin');

        return $user;
    }

    public function test_the_plan_is_cheap_qr_and_unlimited(): void
    {
        $plan = Plan::with('capabilities')->where('slug', 'education')->firstOrFail();

        $this->assertTrue($plan->is_public); // on sale since 2026-12-02 (one of the three public plans)
        $this->assertSame('qr', $plan->engine_type);
        $this->assertSame('unlimited', $plan->billing_model);
        $this->assertSame(1499.0, (float) $plan->price); // owner's line-up 2026-12-02: Starter 599, Education 1499, Ads + CRM 1499
        $this->assertEqualsCanonicalizing(['industry_education', 'billing_collections', 'whatsapp_groups'], $plan->capabilities->pluck('slug')->all());
    }

    public function test_buying_it_sets_up_education_and_opens_only_its_menu(): void
    {
        $client = $this->clientOn('education');

        $this->assertTrue(AccountIndustry::where('account_id', $client->id)->where('industry', 'education')->exists());
        $modules = $client->effectiveModules();
        // 2 users: the owner adds a teacher from Team Management.
        foreach (['industry_modules', 'whatsapp_setup', 'contact_groups', 'dashboard', 'billing', 'team_management'] as $module) {
            $this->assertContains($module, $modules);
        }
        foreach (['send_alert', 'templates', 'lead_crm', 'chatbot', 'developer_api', 'meta_ads'] as $module) {
            $this->assertNotContains($module, $modules, $module);
        }

        $user = $this->admin($client);
        $context = $this->actingAs($user)->getJson('/api/industry/context')->assertOk()->json('data.0');
        $this->assertTrue($context['allowed']);
        $allowed = array_column($context['modules'], 'allowed', 'key');
        foreach (['students', 'batches', 'attendance', 'fees', 'exams', 'alerts', 'announcements'] as $module) {
            $this->assertTrue($allowed[$module], $module);
        }
        $this->actingAs($user)->getJson('/api/industry/education/students')->assertOk();
    }

    public function test_another_plan_is_not_given_education(): void
    {
        $client = $this->clientOn('starter');

        $this->assertFalse(AccountIndustry::where('account_id', $client->id)->exists());
        $this->assertNotContains('industry_modules', $client->effectiveModules());
    }
}
