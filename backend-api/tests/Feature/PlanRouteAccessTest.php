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
use Tests\TestCase;

/**
 * Plan-wise access (owner request 2026-10-18): after buying a plan, a client's admin reaches
 * exactly the areas the plan offers -- no more. For every public plan a fresh client buys it,
 * and one real API route per area is called: each must open (2xx) or be refused (403) as the
 * plan's card promises.
 */
class PlanRouteAccessTest extends TestCase
{
    use RefreshDatabase;

    /** area => a real GET route of that area */
    private const PROBES = [
        'billing' => '/api/billing/plans',
        'analytics' => '/api/analytics/summary',
        'team' => '/api/team/users',
        'whatsapp_setup' => '/api/whatsapp/status',
        'send_inbox' => '/api/whatsapp/inbox/threads',
        'message_logs' => '/api/message-logs',
        // The client's own templates (Send Notification -> My Templates); /api/message-templates is the Super Admin / agent manager.
        'templates' => '/api/alerts/message-templates/mine',
        'contact_groups' => '/api/groups',
        'chatbot_rules' => '/api/chatbot/rules',
        'journeys' => '/api/whatsapp/flows',
        'developer_api' => '/api/developer/api-keys',
        'crm' => '/api/crm/leads',
        'social_accounts' => '/api/social/accounts',
        'social_inbox' => '/api/social/inbox/threads',
        'comment_rules' => '/api/social/comment-rules',
        'social_reports' => '/api/social/reports/summary',
        'meta_ads' => '/api/social/ads',
        // 2026-12-02 — the Education plan's areas.
        'education' => '/api/industry/education/students',
        'education_fees' => '/api/industry/education/fee-items',
        'education_alerts' => '/api/industry/education/alerts/settings',
    ];

    /** The areas each plan's card promises (every other area must be refused). */
    private const PROMISED = [
        // Unlimited QR messages (native groups an add-on), templates, schedule, contact groups, API, logs, analytics; 1 user, no chatbot, no social.
        'starter' => ['billing', 'analytics', 'whatsapp_setup', 'send_inbox', 'message_logs', 'templates', 'contact_groups', 'developer_api'],
        // CRM with WhatsApp only to send from the CRM; 3 users; API key.
        'crm' => ['billing', 'analytics', 'team', 'whatsapp_setup', 'crm', 'developer_api'],
        // Meta API, journeys + chatbot, templates, API; 3 users.
        'meta_growth' => ['billing', 'analytics', 'team', 'whatsapp_setup', 'send_inbox', 'message_logs', 'templates', 'contact_groups', 'chatbot_rules', 'journeys', 'developer_api'],
        // + CRM, Meta Ads and social; 5 users.
        'meta_pro' => ['billing', 'analytics', 'team', 'whatsapp_setup', 'send_inbox', 'message_logs', 'templates', 'contact_groups', 'chatbot_rules', 'journeys', 'developer_api',
            'crm', 'social_accounts', 'social_inbox', 'comment_rules', 'social_reports', 'meta_ads'],
        // 2026-12-02 line-up — Ads + CRM on QR: lead ads, the CRM, social; 3 users; no bulk sending, no API.
        'meta_ads_crm' => ['billing', 'analytics', 'team', 'whatsapp_setup', 'crm', 'social_accounts', 'social_inbox', 'comment_rules', 'social_reports', 'meta_ads'],
        // Education on QR: students, fees, alerts to parents, native WhatsApp groups; 2 users.
        'education' => ['billing', 'analytics', 'team', 'whatsapp_setup', 'contact_groups', 'education', 'education_fees', 'education_alerts'],
        // The website trial mirrors Starter.
        'trial' => ['billing', 'analytics', 'whatsapp_setup', 'send_inbox', 'message_logs', 'templates', 'contact_groups', 'developer_api'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    private function adminOn(string $slug): User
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

        $admin = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $admin->assignRole('admin');

        return $admin;
    }

    /** @return array<string, int> area => status */
    private function probe(User $admin): array
    {
        $statuses = [];
        foreach (self::PROBES as $area => $uri) {
            $this->app['auth']->forgetGuards();
            $statuses[$area] = $this->actingAs($admin)->getJson($uri)->status();
        }

        return $statuses;
    }

    public function test_each_plan_opens_exactly_the_areas_its_card_promises(): void
    {
        $problems = [];
        foreach (self::PROMISED as $slug => $promised) {
            $statuses = $this->probe($this->adminOn($slug));
            foreach ($statuses as $area => $status) {
                $open = $status >= 200 && $status < 300;
                $should = in_array($area, $promised, true);
                if ($open !== $should) {
                    $problems[] = sprintf('%s: %s is %s (HTTP %d) but the plan %s', $slug, $area, $open ? 'OPEN' : 'CLOSED', $status, $should ? 'offers it' : 'does not offer it');
                }
            }
        }

        $this->assertSame([], $problems, "Plan access differs from what the plans offer:\n".implode("\n", $problems));
    }

    /**
     * 2026-10-18: the Create Client form's "Modules from the plan" preview is exactly the menu the
     * client then gets -- the same rules (PlanModules::forPlanTerms), for every plan on sale.
     */
    public function test_the_create_client_preview_is_exactly_the_menu_the_client_gets(): void
    {
        $superAdmin = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $superAdmin->assignRole('super_admin');
        $options = collect($this->actingAs($superAdmin)->getJson('/api/admin/accounts/plan-options')->assertOk()->json('data'))->keyBy('key');

        foreach (array_keys(self::PROMISED) as $slug) {
            if ($slug === 'trial') {
                $this->assertFalse($options->has('trial'), 'the website trial is never offered on the form');

                continue;
            }
            $account = $this->adminOn($slug)->account->fresh();
            $preview = $options[$slug]['modules'];
            sort($preview);
            $real = $account->effectiveModules();
            sort($real);
            $this->assertSame($real, $preview, "{$slug}: the form preview differs from the client's real menu");
        }
        $this->assertSame('whatsapp_messaging', $options['starter']['module_assignment']);
        $this->assertSame('both', $options['meta_pro']['module_assignment']);
    }

    public function test_a_client_created_on_a_plan_gets_its_widgets_and_seats_from_the_plan(): void
    {
        $superAdmin = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $superAdmin->assignRole('super_admin');

        // An old form may still send a seat override and a widget set: on a plan they are ignored.
        $this->actingAs($superAdmin)->postJson('/api/admin/accounts', [
            'company_name' => 'Plan Client', 'status' => 'active', 'account_type' => 'client',
            'module_assignment' => 'social_media', 'max_users_limit' => 9,
            'admin_name' => 'Owner', 'admin_email' => 'owner-'.uniqid().'@example.com', 'admin_password' => 'Secret123!', 'primary_phone' => '9800000000', 'admin_phone' => '9800000001',
            'plan_key' => 'starter', 'payment_method' => 'cash',
        ])->assertCreated();

        $account = \App\Models\Account::query()->where('company_name', 'Plan Client')->firstOrFail();
        $this->assertSame('whatsapp_messaging', $account->module_assignment);
        $this->assertNull($account->max_users_limit);
        $this->assertSame(1, $account->userLimit());
        $this->assertNotContains('team_management', $account->effectiveModules());
    }

    public function test_a_crm_client_gets_contact_groups_only_with_the_native_groups_add_on(): void
    {
        $admin = $this->adminOn('crm');
        $this->actingAs($admin)->getJson('/api/groups')->assertForbidden();

        \App\Models\AccountEntitlement::create([
            'account_id' => $admin->account_id,
            'capability_id' => \App\Models\Capability::where('slug', 'whatsapp_groups')->value('id'),
            'source' => \App\Services\Billing\ModuleAddonService::ADDON_SOURCE,
        ]);

        $this->app['auth']->forgetGuards();
        $this->actingAs($admin->fresh())->getJson('/api/groups')->assertOk();
    }

    public function test_group_add_ons_are_offered_only_on_a_qr_plan(): void
    {
        foreach (['starter' => true, 'crm' => true, 'meta_growth' => false, 'meta_pro' => false] as $slug => $qr) {
            $admin = $this->adminOn($slug);
            $this->app['auth']->forgetGuards();
            $offers = collect($this->actingAs($admin)->getJson('/api/module-addons')->assertOk()->json('offers'))->pluck('module')->all();
            $this->assertSame($qr, in_array('whatsapp_groups', $offers, true), "{$slug}: native groups offer");

            $request = $this->actingAs($admin)->postJson('/api/module-addons/request', ['module' => 'whatsapp_groups', 'units' => 1]);
            $qr ? $request->assertCreated() : $request->assertStatus(422)->assertJsonPath('error_code', 'not_for_your_plan');
        }
    }

    public function test_an_account_that_is_not_on_a_plan_keeps_contact_groups(): void
    {
        $account = Account::factory()->create(['account_type' => 'client', 'modules_from_plan' => false]);
        $this->assertContains('contact_groups', $account->effectiveModules());
    }
}
