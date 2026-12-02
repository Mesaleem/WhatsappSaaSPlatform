<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Contact;
use App\Models\CrmLead;
use App\Models\CrmLeadSetting;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\User;
use App\Models\WhatsAppSession;
use App\Services\Access\ProviderCapabilityService;
use App\Services\Billing\InvoiceCreditService;
use App\Services\Billing\PlanRepository;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Owner decisions 2026-12-02: (1) three plans on sale (Starter, Ads + CRM on QR, Education)
 * plus Custom; (2) a WhatsApp alert with the lead's details for every new lead, over QR.
 */
class ThreePlanLineupAndLeadAlertTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        Http::fake(['*' => Http::response(['success' => true, 'messageId' => 'wamid.1'], 200)]);
    }

    private function clientOn(string $slug, array $attrs = []): Account
    {
        $account = Account::factory()->create($attrs + ['account_type' => 'client', 'primary_phone' => '9800000001']);
        $plan = Plan::where('slug', $slug)->firstOrFail();
        $invoice = new Invoice([
            'account_id' => $account->id, 'invoice_number' => 'INV-'.uniqid(), 'plan_key' => $slug, 'plan_label' => $plan->label,
            'amount' => $plan->price, 'tax_amount' => 0, 'total_amount' => $plan->price, 'currency' => 'INR',
            'payment_gateway' => 'manual', 'status' => 'pending',
        ]);
        $invoice->capturePlanTerms($plan)->save();
        app(InvoiceCreditService::class)->markPaidAndCreditQuota($invoice->id, 'pay_'.uniqid());
        WhatsAppSession::create(['account_id' => $account->id, 'status' => 'connected']);

        return $account->fresh();
    }

    private function member(Account $account, array $attrs = []): User
    {
        $user = User::factory()->create($attrs + ['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('admin');

        return $user;
    }

    private function newLead(Account $account, string $source, string $phone = '9811112222', array $attrs = []): CrmLead
    {
        $contact = Contact::factory()->forAccount($account)->create(['phone_number' => $phone, 'name' => 'Priya Sharma']);

        return CrmLead::create($attrs + ['account_id' => $account->id, 'contact_id' => $contact->id, 'source' => $source]);
    }

    /** @return array<int, HttpRequest> requests to the QR engine whose body mentions a new lead */
    private function alertsSent(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (HttpRequest $r) => str_contains($r->body(), 'New lead'))->values()->all();
    }

    // ---------------------------------------------------------------- plan line-up

    public function test_three_plans_are_on_sale_and_the_rest_are_hidden_but_active(): void
    {
        $onSale = app(PlanRepository::class)->purchasable()->pluck('slug')->all();
        $this->assertSame(['starter', 'education', 'meta_ads_crm'], $onSale);

        foreach (['growth', 'business', 'crm', 'meta_growth', 'meta_pro'] as $slug) {
            $this->assertTrue((bool) Plan::where('slug', $slug)->value('is_active'), "{$slug} stays active for its clients");
        }

        $ads = Plan::where('slug', 'meta_ads_crm')->first();
        $this->assertSame('Ads + CRM', $ads->label);
        $this->assertSame('qr', $ads->engine_type);
        $this->assertSame(['ads', 'crm', 'social'], $ads->capabilities()->pluck('slug')->sort()->values()->all());
    }

    public function test_an_ads_and_crm_client_on_qr_gets_ads_social_and_crm(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        $modules = $account->effectiveModules();

        foreach (['meta_ads', 'social_accounts', 'lead_crm', 'whatsapp_setup'] as $module) {
            $this->assertContains($module, $modules);
        }
        $this->assertNotContains('send_alert', $modules, 'no general WhatsApp sending on this plan');

        $admin = $this->member($account);
        $this->actingAs($admin)->getJson('/api/crm/leads')->assertOk();
        $this->actingAs($admin)->getJson('/api/social/accounts')->assertOk();
    }

    public function test_the_migration_moves_an_existing_installation_to_the_new_line_up(): void
    {
        // The line-up before this change.
        Plan::whereIn('slug', ['crm', 'meta_growth', 'meta_pro'])->update(['is_public' => true]);
        Plan::where('slug', 'education')->update(['is_public' => false]);
        $qr = DB::table('providers')->where('slug', 'qr')->value('id');
        $ads = DB::table('capabilities')->where('slug', 'ads')->value('id');
        DB::table('provider_capabilities')->where('provider_id', $qr)->where('capability_id', $ads)->update(['supported' => false]);
        Cache::flush();
        $this->assertFalse(app(ProviderCapabilityService::class)->supports('qr', 'ads'));

        $migration = require database_path('migrations/2026_12_02_120000_three_plan_lineup.php');
        $migration->up();

        $this->assertTrue(app(ProviderCapabilityService::class)->supports('qr', 'ads'));
        $this->assertSame(['starter', 'education', 'meta_ads_crm'], app(PlanRepository::class)->purchasable()->pluck('slug')->all());

        $migration->down();
        $this->assertFalse(app(ProviderCapabilityService::class)->supports('qr', 'ads'));
        $this->assertContains('crm', app(PlanRepository::class)->purchasable()->pluck('slug')->all());
    }

    // ---------------------------------------------------------------- new-lead WhatsApp alert

    public function test_a_new_lead_sends_its_details_to_the_assigned_person_on_whatsapp(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        $owner = $this->member($account, ['name' => 'Ravi', 'phone_number' => '9822223333']);
        $this->newLead($account, CrmLead::SOURCE_WEBSITE, attrs: ['assigned_user_id' => $owner->id]);

        $alerts = $this->alertsSent();
        $this->assertCount(1, $alerts);
        $body = $alerts[0]->body();
        $this->assertStringContainsString('919822223333', $body, 'to the assignee');
        $this->assertStringContainsString('Priya Sharma', $body);
        $this->assertStringContainsString('919811112222', $body, "the lead's phone");
        $this->assertStringContainsString('Website', $body);
        $this->assertStringContainsString('Ravi', $body);
    }

    public function test_without_an_assignee_it_goes_to_the_alert_number_then_the_main_phone(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        CrmLeadSetting::for($account->id)->fill(['whatsapp_alert_number' => '+91 98333 44444'])->save();
        $this->newLead($account, CrmLead::SOURCE_API);
        $this->assertStringContainsString('919833344444', $this->alertsSent()[0]->body());

        CrmLeadSetting::for($account->id)->fill(['whatsapp_alert_number' => null])->save();
        $this->newLead($account, CrmLead::SOURCE_WHATSAPP, '9811115555');
        $this->assertStringContainsString('919800000001', $this->alertsSent()[1]->body(), "the account's main phone");
    }

    public function test_no_alert_when_switched_off_for_a_manual_lead_or_a_meta_lead_form_lead(): void
    {
        $account = $this->clientOn('meta_ads_crm');

        $this->newLead($account, CrmLead::SOURCE_MANUAL);
        $this->assertCount(0, $this->alertsSent(), 'a lead typed in by hand');

        $capture = \App\Models\Lead::create(['account_id' => $account->id, 'provider' => 'meta', 'provider_lead_id' => 'lg_'.uniqid(), 'phone' => '919811116666']);
        $this->newLead($account, CrmLead::SOURCE_META_AD, '9811116666', ['capture_lead_id' => $capture->id]);
        $this->assertCount(0, $this->alertsSent(), 'the lead-form webhook sends its own alert');

        CrmLeadSetting::for($account->id)->fill(['whatsapp_alert' => false])->save();
        $this->newLead($account, CrmLead::SOURCE_WEBSITE, '9811117777');
        $this->assertCount(0, $this->alertsSent(), 'switched off');
    }

    public function test_no_alert_on_a_meta_engine_account(): void
    {
        $account = $this->clientOn('meta_pro');
        $this->newLead($account, CrmLead::SOURCE_WEBSITE);

        $this->assertCount(0, $this->alertsSent());
    }

    public function test_the_alert_settings_are_saved_and_validated(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        $admin = $this->member($account);

        $this->actingAs($admin)->getJson('/api/crm/lead-settings')->assertOk()
            ->assertJsonPath('data.whatsapp_alert', true)->assertJsonPath('data.whatsapp_alert_number', null);

        $base = ['assign_mode' => 'none', 'notify_assignee' => true, 'whatsapp_inbound_leads' => false];
        $this->actingAs($admin)->putJson('/api/crm/lead-settings', $base + ['whatsapp_alert' => false, 'whatsapp_alert_number' => '+91 98333 44444'])
            ->assertOk()->assertJsonPath('data.whatsapp_alert', false)->assertJsonPath('data.whatsapp_alert_number', '+91 98333 44444');
        $this->actingAs($admin)->putJson('/api/crm/lead-settings', $base + ['whatsapp_alert_number' => 'call me'])
            ->assertStatus(422)->assertJsonValidationErrors('whatsapp_alert_number');
        // An older client that does not send the new fields keeps the saved values.
        $this->actingAs($admin)->putJson('/api/crm/lead-settings', $base)->assertOk()->assertJsonPath('data.whatsapp_alert', false);
    }

    /** A database that ran an earlier draft of the Ads plan (Meta engine, no social) is put right. */
    public function test_the_lineup_migration_repairs_an_early_draft_of_the_ads_plan(): void
    {
        $plan = Plan::where('slug', 'meta_ads_crm')->firstOrFail();
        DB::table('plans')->where('id', $plan->id)->update(['engine_type' => 'meta', 'label' => 'Meta Ads']);
        $plan->capabilities()->detach(DB::table('capabilities')->where('slug', 'social')->value('id'));

        $migration = require database_path('migrations/2026_12_02_120000_three_plan_lineup.php');
        $migration->up();
        $migration->up(); // idempotent

        $plan = $plan->fresh();
        $this->assertSame('qr', $plan->engine_type);
        $this->assertSame('Ads + CRM', $plan->label);
        $slugs = $plan->capabilities()->pluck('slug')->sort()->values()->all();
        $this->assertSame(['ads', 'crm', 'social'], $slugs);
    }
}
