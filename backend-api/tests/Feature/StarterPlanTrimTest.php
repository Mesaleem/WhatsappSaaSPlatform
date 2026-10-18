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
use Tests\TestCase;

/**
 * Starter trimmed (owner request 2026-10-17): no keyword chatbot, no Facebook & Instagram, one
 * user (no Team Users page). The menu, the dashboard and the backend follow the plan.
 */
class StarterPlanTrimTest extends TestCase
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

    public function test_native_whatsapp_groups_are_a_paid_add_on_on_starter_and_contact_groups_stay_free(): void
    {
        $client = $this->clientOn('starter');
        $owner = $this->admin($client);

        $this->assertFalse(app(\App\Services\Access\AccessControlService::class)->canTenant($client, 'whatsapp_groups'), 'native groups are not part of Starter');
        $this->actingAs($owner)->getJson('/api/groups')->assertOk();
        $this->actingAs($owner)->postJson('/api/module-addons/request', ['module' => 'whatsapp_groups', 'units' => 1])->assertCreated();
    }

    public function test_starter_has_no_chatbot_social_or_team_page(): void
    {
        $modules = $this->clientOn('starter')->effectiveModules();

        foreach (['chatbot', 'social_accounts', 'social_inbox', 'comment_automation', 'reports', 'team_management'] as $gone) {
            $this->assertNotContains($gone, $modules, "Starter must not include {$gone}");
        }
        foreach (['whatsapp_setup', 'send_alert', 'templates', 'message_logs', 'developer_api', 'dashboard', 'analytics', 'billing'] as $kept) {
            $this->assertContains($kept, $modules, "Starter keeps {$kept}");
        }
        $this->assertSame(1, Plan::where('slug', 'starter')->value('max_users'));
    }

    public function test_starter_is_refused_by_the_chatbot_and_team_endpoints(): void
    {
        $owner = $this->admin($this->clientOn('starter'));

        $this->actingAs($owner)->getJson('/api/chatbot/rules')->assertForbidden();
        $this->actingAs($owner)->getJson('/api/team/users')->assertForbidden();
    }

    public function test_plans_with_automation_keep_the_chatbot_and_multi_user_plans_keep_the_team_page(): void
    {
        $metaGrowth = $this->clientOn('meta_growth')->effectiveModules();
        $this->assertContains('chatbot', $metaGrowth);
        $this->assertContains('team_management', $metaGrowth);

        $this->assertContains('team_management', $this->clientOn('crm')->effectiveModules());
    }

    public function test_an_account_user_override_above_one_brings_the_team_page_back(): void
    {
        $client = $this->clientOn('starter');
        $client->forceFill(['max_users_limit' => 3])->save();

        $this->assertContains('team_management', $client->fresh()->effectiveModules());
    }

    public function test_the_migration_fixes_a_saved_website_starter_card(): void
    {
        DB::table('site_contents')->insert([
            'key' => 'pricing',
            'value' => json_encode(['plan_features' => [
                ['plan' => 'starter', 'features' => [
                    'Unlimited WhatsApp messages',
                    'Keyword chatbot rules — automatic replies 24×7',
                    'Facebook & Instagram — connect Pages, publish posts, social inbox',
                    'Team users with roles',
                ]],
                ['plan' => 'meta_pro', 'features' => ['Team users with roles']],
            ]], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (require database_path('migrations/2026_10_17_100000_trim_starter_plan.php'))->up();

        $saved = json_decode(DB::table('site_contents')->where('key', 'pricing')->value('value'), true);
        $this->assertSame(['Unlimited WhatsApp messages', '1 user login'], $saved['plan_features'][0]['features']);
        $this->assertSame(['Team users with roles'], $saved['plan_features'][1]['features'], 'other plans are untouched');
    }
}
