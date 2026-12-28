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

    public function test_meta_contact_settings_are_optional_and_independent_of_other_lead_alerts(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        $admin = $this->member($account);
        $base = ['assign_mode' => 'none', 'notify_assignee' => false, 'whatsapp_inbound_leads' => false];
        $settings = ['meta_alert_phone' => '+91 98000 00111', 'meta_alert_email' => 'sales@example.test', 'meta_email_enabled' => true];
        $this->actingAs($admin)->putJson('/api/crm/lead-settings', $base + $settings)->assertOk()->assertJson(['data' => $settings]);
        $this->actingAs($admin)->putJson('/api/crm/lead-settings', $base)->assertOk()->assertJson(['data' => $settings]);
        $this->actingAs($admin)->putJson('/api/crm/lead-settings', $base + ['meta_alert_phone' => '123', 'meta_alert_email' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors(['meta_alert_phone', 'meta_alert_email']);
        $this->assertSame('9800000001', $account->fresh()->primary_phone);
    }

    private function capture(Account $account, string $phone, ?bool $consent = true): CrmLead
    {
        $capture = \App\Models\Lead::create([
            'account_id' => $account->id, 'provider' => 'meta', 'provider_lead_id' => uniqid('form'),
            'lead_name' => 'Contact '.$phone, 'lead_phone' => $phone,
        ]);
        $lead = $this->newLead($account, CrmLead::SOURCE_META_AD, $phone, ['capture_lead_id' => $capture->id]);
        $lead->contact->update(['marketing_opt_in' => $consent]);
        return $lead;
    }

    public function test_ads_crm_follow_up_is_scoped_deduplicated_and_rechecks_conversions(): void
    {
        config(['app.url' => 'https://app.example.test/WebHubs']);
        $account = $this->clientOn('meta_ads_crm');
        $admin = $this->member($account);
        $this->assertNotContains('send_alert', $account->effectiveModules());
        \App\Models\WhatsAppNumber::updateOrCreate(['account_id' => $account->id, 'is_default' => true],
            ['phone_number' => '919800000001', 'is_included' => true, 'status' => 'linked']);
        $first = $this->capture($account, '919800000002');
        $second = $this->capture($account, '919800000003');
        $this->capture($account, '919800000004', null);
        $this->capture($account, '919800000005')->contact->update(['opted_out_at' => now()]);
        $won = $this->capture($account, '919800000006');
        CrmLead::whereKey($won->id)->update(['status' => 'converted', 'converted_at' => now()]);
        $foreign = $this->capture($this->clientOn('meta_ads_crm'), '919800000007');
        $duplicate = $first->captureLead->replicate();
        $duplicate->provider_lead_id = uniqid('dup');
        $duplicate->save();
        CrmLead::create(['account_id' => $account->id, 'contact_id' => $first->contact_id,
            'capture_lead_id' => $duplicate->id, 'source' => CrmLead::SOURCE_META_AD]);

        $url = '/api/social/leads/follow-up';
        $this->actingAs($admin);
        $preview = ['mode' => 'preview', 'audience' => 'all'];
        $this->postJson($url, ['mode' => 'preview', 'audience' => 'selected'])->assertUnprocessable();
        $this->postJson($url, ['mode' => 'preview', 'audience' => 'selected', 'ids' => [$first->capture_lead_id, $foreign->capture_lead_id, $won->capture_lead_id]])
            ->assertOk()->assertJsonPath('count', 1);
        $this->postJson($url, $preview + ['search' => '919800000003'])->assertOk()->assertJsonPath('count', 1);
        $token = $this->postJson($url, $preview)->assertOk()->assertJsonPath('count', 2)->json('token');
        $send = ['mode' => 'send', 'audience' => 'all', 'text' => 'Our new offer', 'token' => $token];
        $this->postJson($url, $send + ['image_path' => 'social-media/999/foreign.jpg'])->assertUnprocessable();
        \Illuminate\Support\Facades\Storage::fake(config('social.media.disk', 'public'));
        $path = 'social-media/'.$account->id.'/'.\Illuminate\Support\Str::uuid().'.jpg';
        \Illuminate\Support\Facades\Storage::disk(config('social.media.disk', 'public'))->put($path, 'image');
        $this->postJson($url, $send + ['image_path' => $path])->assertCreated()->assertJsonPath('count', 2);
        $this->postJson($url, $send)->assertConflict();
        $batch = \App\Models\MessageBatch::sole();
        $this->assertStringEndsWith($path, $batch->media_url);
        $history = '/api/social/leads/follow-ups';
        $this->getJson($history)->assertOk()->assertJsonPath('data.0.total', 2);
        $this->postJson($history.'/'.$batch->id, ['action' => 'pause'])->assertOk()->assertJsonPath('status', 'paused');
        $this->postJson($history.'/'.$batch->id, ['action' => 'resume'])->assertOk()->assertJsonPath('status', 'running');
        $this->assertSame(['919800000002', '919800000003'], $batch->items()->orderBy('sequence')->pluck('phone')->all());
        CrmLead::whereKey($first->id)->update(['status' => 'converted', 'converted_at' => now()]);
        $second->contact->update(['opted_out_at' => now()]);
        foreach ($batch->items as $item) {
            $item->update(['status' => 'sending']);
            app(\App\Services\Batches\MessageBatchService::class)->sendQueuedItem($item->id);
            $this->assertSame('cancelled', $item->refresh()->status);
        }
        $this->assertSame('completed', $batch->refresh()->status);
        $this->assertSame(0, $batch->sent_count);
        $this->getJson($history)->assertOk()->assertJsonPath('data.0.skipped', 2);
    }

    public function test_eligible_follow_up_dispatches_one_photo_and_caption_and_never_opens_general_bulk(): void
    {
        config(['app.url' => 'https://app.example.test/WebHubs']);
        $account = $this->clientOn('meta_ads_crm');
        $admin = $this->member($account);
        \App\Models\WhatsAppNumber::updateOrCreate(['account_id' => $account->id, 'is_default' => true],
            ['phone_number' => '919800000001', 'is_included' => true, 'status' => 'linked']);
        $lead = $this->capture($account, '919800000009');
        $this->actingAs($admin);
        $url = '/api/social/leads/follow-up';
        $audience = ['audience' => 'selected', 'ids' => [$lead->capture_lead_id]];
        $token = $this->postJson($url, $audience + ['mode' => 'preview'])->assertOk()->json('token');
        \Illuminate\Support\Facades\Storage::fake(config('social.media.disk', 'public'));
        $path = 'social-media/'.$account->id.'/'.\Illuminate\Support\Str::uuid().'.jpg';
        \Illuminate\Support\Facades\Storage::disk(config('social.media.disk', 'public'))->put($path, 'image');
        $this->postJson($url, $audience + ['mode' => 'send', 'token' => $token, 'image_path' => $path, 'text' => 'New collection'])->assertCreated();
        $batch = \App\Models\MessageBatch::sole();
        $item = $batch->items()->sole();
        $item->update(['status' => 'sending']);
        app(\App\Services\Batches\MessageBatchService::class)->sendQueuedItem($item->id);
        app(\App\Services\Batches\MessageBatchService::class)->sendQueuedItem($item->id);
        $this->assertSame('sent', $item->refresh()->status, $item->error ?? 'No dispatch');
        $this->assertSame(1, $batch->refresh()->sent_count);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->body(), 'New collection') && str_contains($r->body(), basename($path)));
        $this->getJson('/api/alerts/message-batches')->assertForbidden();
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
