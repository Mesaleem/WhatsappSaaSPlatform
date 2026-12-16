<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AdCampaign;
use App\Models\Contact;
use App\Models\CrmLead;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\InvoiceCreditService;
use App\Services\Crm\CrmLeadService;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 2026-12-02 (owner request) — import / export for the CRM (leads, contacts, companies, deals,
 * payments, products) and the Social leads list: filters, tenant isolation, role and plan gates,
 * sample files, per-row import results and CSV-injection escaping.
 */
class CrmImportExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    // ------------------------------------------------------------------ fixtures

    /** A client on a plan, paid the real way (invoice → entitlements). */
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

    private function member(?Account $account, string ...$roles): User
    {
        $user = User::factory()->create(['account_id' => $account?->id, 'is_active' => true]);
        $user->assignRole($roles);

        return $user->fresh();
    }

    private function lead(Account $account, string $phone, ?string $name, array $extra = []): CrmLead
    {
        return app(CrmLeadService::class)->create($account, ['phone_number' => $phone, 'name' => $name, 'source' => CrmLead::SOURCE_MANUAL] + $extra);
    }

    /** @return list<list<string>> the CSV rows (header first), BOM stripped */
    private function csv(TestResponse $response): array
    {
        $body = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body, 'UTF-8 BOM for Excel');
        $lines = array_values(array_filter(preg_split('/\r?\n/', substr($body, 3)), fn ($l) => $l !== ''));

        return array_map(fn ($l) => str_getcsv($l), $lines);
    }

    private function upload(string $name, string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    // ------------------------------------------------------------------ routes carry the list's gates

    public function test_every_new_route_carries_the_same_gates_as_its_list_route(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->keyBy(fn ($r) => implode('|', $r->methods()).' '.$r->uri());
        $gates = fn (string $key) => collect($routes[$key]->gatherMiddleware())->reject(fn ($m) => str_starts_with($m, 'throttle'))->sort()->values()->all();

        $pairs = [
            'GET|HEAD api/crm/leads/export' => 'GET|HEAD api/crm/leads',
            'GET|HEAD api/crm/leads/import-template' => 'GET|HEAD api/crm/leads',
            'POST api/crm/leads/import' => 'POST api/crm/leads',
            'GET|HEAD api/crm/contacts/export' => 'GET|HEAD api/crm/contacts',
            'GET|HEAD api/crm/contacts/import-template' => 'GET|HEAD api/crm/contacts',
            'POST api/crm/contacts/import' => 'POST api/crm/contacts',
            'GET|HEAD api/crm/companies/export' => 'GET|HEAD api/crm/companies',
            'GET|HEAD api/crm/deals/export' => 'GET|HEAD api/crm/deals',
            'GET|HEAD api/crm/products/export' => 'GET|HEAD api/crm/products',
            'GET|HEAD api/crm/payments/export' => 'GET|HEAD api/crm/payments',
            'GET|HEAD api/social/leads/export' => 'GET|HEAD api/social/leads',
        ];
        foreach ($pairs as $new => $list) {
            $this->assertSame($gates($list), $gates($new), "{$new} must carry the gates of {$list}");
        }
        foreach (['POST api/crm/leads/import', 'POST api/crm/contacts/import'] as $import) {
            $this->assertContains('throttle:10,1', $routes[$import]->gatherMiddleware(), "{$import} is throttled");
        }
        $this->assertContains('permission:manage-crm-documents', $routes['GET|HEAD api/crm/products/export']->gatherMiddleware());
        $this->assertContains('permission:manage-crm-payments', $routes['GET|HEAD api/crm/payments/export']->gatherMiddleware());
    }

    // ------------------------------------------------------------------ export content + filters

    public function test_lead_export_lists_the_accounts_leads_and_honours_the_list_filters(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        $admin = $this->member($account, 'admin');
        $this->lead($account, '919811100001', 'Ravi', ['company_name' => 'Kumar Traders']);
        $contacted = $this->lead($account, '919811100002', 'Meena');
        app(CrmLeadService::class)->changeStatus($contacted, CrmLead::STATUS_CONTACTED);

        $rows = $this->csv($this->actingAs($admin)->get('/api/crm/leads/export')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8'));
        $this->assertSame(['ID', 'Name', 'Phone', 'Email', 'Status'], array_slice($rows[0], 0, 5));
        $this->assertCount(3, $rows);
        $this->assertEqualsCanonicalizing(['Ravi', 'Meena'], array_column(array_slice($rows, 1), 1));

        $filtered = $this->csv($this->actingAs($admin)->get('/api/crm/leads/export?status=contacted')->assertOk());
        $this->assertCount(2, $filtered);
        $this->assertSame(['Meena', '919811100002', '', 'contacted'], array_slice($filtered[1], 1, 4));

        $searched = $this->csv($this->actingAs($admin)->get('/api/crm/leads/export?search=Ravi')->assertOk());
        $this->assertCount(2, $searched);
        $this->assertSame('Kumar Traders', $searched[1][8]);

        // A bad filter is the same 422 as on the list.
        $this->actingAs($admin)->getJson('/api/crm/leads/export?status=bogus')->assertStatus(422);

        // Excel.
        $xlsx = $this->actingAs($admin)->get('/api/crm/leads/export?format=xlsx')->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringStartsWith('PK', $xlsx->getContent());
        $this->assertStringContainsString('crm-leads-', (string) $xlsx->headers->get('Content-Disposition'));
    }

    public function test_a_sales_user_exports_only_the_leads_assigned_to_them(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        $sales = $this->member($account, 'sales');
        $this->lead($account, '919811100011', 'Mine', ['assigned_user_id' => $sales->id]);
        $this->lead($account, '919811100012', 'Not mine', ['assigned_user_id' => $this->member($account, 'admin')->id]);

        $rows = $this->csv($this->actingAs($sales)->get('/api/crm/leads/export')->assertOk());
        $this->assertSame(['Mine'], array_column(array_slice($rows, 1), 1));
    }

    public function test_instant_lead_source_is_an_exact_unique_ad_match_in_the_current_account(): void
    {
        $client = $this->clientOn('meta_ads_crm');
        $other = $this->clientOn('meta_ads_crm');
        $this->actingAs($this->member($client, 'admin'));
        $url = '/api/social/leads';
        $id = '120252625572270544';
        foreach ([$id, 'external', null, 'duplicate'] as $i => $adId) {
            $lead = Lead::create(['account_id' => $client->id, 'provider' => 'meta',
                'provider_lead_id' => "submission-$i", 'form_id' => 'shared-form', 'ad_id' => $adId,
                'lead_name' => "Contact $i"]);
            $ids[] = $lead->id;
        }
        foreach ([[$client, $id, 'Salon appointments'], [$other, $id, 'Private campaign'],
            [$other, 'external', 'Private campaign'], [$client, 'duplicate', 'One'], [$client, 'duplicate', 'Two']] as $i => [$account, $adId, $name]) {
            AdCampaign::create(['account_id' => $account->id, 'meta_campaign_id' => "campaign-$i",
                'meta_ad_id' => $adId, 'name' => $name, 'objective' => 'LEAD_GENERATION', 'daily_budget' => 100]);
        }
        $rows = $this->getJson($url)->assertOk()->assertJsonPath('total', 4)->assertDontSee('Private campaign')->json('data');
        $this->assertSame(['Salon appointments - Ad'], array_values(array_filter(array_column($rows, 'ad_name'))));
        $this->getJson($url.'/'.$ids[0])->assertOk()->assertJsonPath('ad_name', 'Salon appointments - Ad')
            ->assertJsonPath('campaign_name', 'Salon appointments')->assertJsonPath('ad_id', $id);
        foreach (array_slice($ids, 1) as $leadId) {
            $this->getJson($url.'/'.$leadId)->assertOk()->assertJsonPath('ad_name', null);
        }
        $this->getJson($url.'?search=Private')->assertJsonPath('total', 0);
        $this->getJson($url.'?search='.$id)->assertJsonPath('total', 1);
        $this->getJson($url.'?search=Salon')->assertJsonPath('data.0.id', $ids[0]);
        $campaign = AdCampaign::where('name', 'Salon appointments')->firstOrFail();
        $this->getJson($url.'?campaign_id='.$campaign->id)->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $ids[0]);
        $this->getJson($url.'?campaign_id='.AdCampaign::forAccount($other->id)->value('id'))->assertNotFound();
        $this->assertCount(2, $this->csv($this->get($url.'/export?campaign_id='.$campaign->id)->assertOk()));
        $csv = $this->csv($this->get($url.'/export?search=Salon')->assertOk());
        $this->assertCount(2, $csv);
        $this->assertSame(['Salon appointments - Ad', 'Salon appointments'], array_slice($csv[1], -2));
    }

    public function test_the_other_crm_lists_and_social_leads_export(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        $admin = $this->member($account, 'admin');
        Contact::factory()->create(['account_id' => $account->id, 'name' => 'Asha', 'phone_number' => '919811100021']);
        Contact::factory()->create(['account_id' => $account->id, 'name' => 'Bala', 'phone_number' => '919811100022']);
        $this->actingAs($admin)->postJson('/api/crm/companies', ['name' => 'Acme Pvt Ltd'])->assertCreated();
        $this->actingAs($admin)->postJson('/api/crm/companies', ['name' => 'Zen Corp'])->assertCreated();
        $this->actingAs($admin)->postJson('/api/crm/deals', ['name' => 'Big order', 'value' => '25000'])->assertCreated();
        $this->actingAs($admin)->postJson('/api/crm/products', ['name' => 'Widget', 'unit_price' => '100', 'tax_rate' => '18'])->assertCreated();
        $this->actingAs($admin)->postJson('/api/crm/payments', ['amount' => '500', 'method' => 'cash', 'reference' => 'REF-1'])->assertCreated();
        Lead::create(['account_id' => $account->id, 'provider' => 'meta', 'provider_lead_id' => 'meta:1', 'lead_name' => 'Grace', 'lead_phone' => '919811100023']);

        $contacts = $this->csv($this->actingAs($admin)->get('/api/crm/contacts/export?search=Asha')->assertOk());
        $this->assertCount(2, $contacts);
        $this->assertSame(['Asha', '919811100021'], array_slice($contacts[1], 1, 2));

        $companies = $this->csv($this->actingAs($admin)->get('/api/crm/companies/export?search=Acme')->assertOk());
        $this->assertSame(['Acme Pvt Ltd'], array_column(array_slice($companies, 1), 1));

        $deals = $this->csv($this->actingAs($admin)->get('/api/crm/deals/export')->assertOk());
        $this->assertSame('Big order', $deals[1][2]);
        $this->assertSame('25000.00', $deals[1][3]);

        $products = $this->csv($this->actingAs($admin)->get('/api/crm/products/export')->assertOk());
        $this->assertSame(['Widget', 'Yes'], [$products[1][2], $products[1][9]]);

        $payments = $this->csv($this->actingAs($admin)->get('/api/crm/payments/export?search=REF-1')->assertOk());
        $this->assertCount(2, $payments);
        $this->assertSame(['500.00', 'cash', 'REF-1'], [$payments[1][3], $payments[1][5], $payments[1][6]]);
        $this->assertCount(1, $this->csv($this->actingAs($admin)->get('/api/crm/payments/export?search=nothing')->assertOk()));

        $social = $this->csv($this->actingAs($admin)->get('/api/social/leads/export')->assertOk());
        $this->assertSame(['Grace', '919811100023'], array_slice($social[1], 1, 2));
    }

    // ------------------------------------------------------------------ tenant isolation

    public function test_another_accounts_rows_never_appear_and_a_foreign_account_id_is_refused(): void
    {
        $mine = $this->clientOn('meta_ads_crm');
        $other = $this->clientOn('meta_ads_crm');
        $admin = $this->member($mine, 'admin');
        $this->lead($mine, '919811100031', 'Mine');
        $this->lead($other, '919811100032', 'Theirs');
        Contact::factory()->create(['account_id' => $other->id, 'name' => 'Their contact', 'phone_number' => '919811100033']);
        Lead::create(['account_id' => $other->id, 'provider' => 'meta', 'provider_lead_id' => 'meta:2', 'lead_name' => 'Their social lead', 'lead_phone' => '919811100034']);

        // A client's ?account_id= is ignored: still only its own rows.
        foreach (['/api/crm/leads/export', '/api/crm/contacts/export', '/api/social/leads/export'] as $path) {
            $body = $this->actingAs($admin)->get($path.'?account_id='.$other->id)->assertOk()->streamedContent();
            $this->assertStringNotContainsString('Their', $body, $path);
            $this->assertStringNotContainsString('91981110003'.'2', $body, $path);
        }

        // An agent naming an account outside its tree, and a Super Admin naming no real account: refused.
        $agent = Account::factory()->create(['account_type' => 'agent']);
        $this->actingAs($this->member($agent, 'admin', 'agent'))->getJson('/api/crm/leads/export?account_id='.$other->id)->assertNotFound();
        $this->actingAs($this->member(null, 'super_admin'))->getJson('/api/crm/leads/export?account_id=999999')->assertNotFound();

        // A Super Admin who picks the client gets exactly that client's rows.
        $rows = $this->csv($this->actingAs($this->member(null, 'super_admin'))->get('/api/crm/leads/export?account_id='.$other->id)->assertOk());
        $this->assertSame(['Theirs'], array_column(array_slice($rows, 1), 1));

        // An import lands in the caller's account only.
        $this->actingAs($admin)->post('/api/crm/contacts/import?account_id='.$other->id, ['file' => $this->upload('c.csv', "phone,name\n919811100035,New one\n")], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame($mine->id, Contact::where('phone_number', '919811100035')->value('account_id'));
    }

    // ------------------------------------------------------------------ role + plan gates

    public function test_a_role_without_the_permission_gets_403(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        $user = $this->member($account, 'user');

        foreach (['/api/crm/leads/export', '/api/crm/leads/import-template', '/api/crm/contacts/export', '/api/crm/contacts/import-template', '/api/crm/companies/export', '/api/crm/deals/export', '/api/social/leads/export'] as $path) {
            $this->actingAs($user)->getJson($path)->assertForbidden();
        }
        $this->actingAs($user)->post('/api/crm/contacts/import', ['file' => $this->upload('c.csv', "phone\n919811100041\n")], ['Accept' => 'application/json'])->assertForbidden();
        $this->assertSame(0, Contact::where('account_id', $account->id)->count());

        // CRM but not the sales permissions: products / payments exports refused.
        $marketer = $this->member($account, 'social_marketer');
        $this->actingAs($marketer)->getJson('/api/crm/leads/export')->assertOk();
        $this->actingAs($marketer)->getJson('/api/crm/products/export')->assertForbidden();
        $this->actingAs($marketer)->getJson('/api/crm/payments/export')->assertForbidden();
    }

    public function test_a_plan_without_crm_is_refused(): void
    {
        $account = $this->clientOn('starter');
        $admin = $this->member($account, 'admin');

        foreach (['/api/crm/leads/export', '/api/crm/leads/import-template', '/api/crm/contacts/export', '/api/crm/contacts/import-template'] as $path) {
            $this->actingAs($admin)->getJson($path)->assertForbidden();
        }
        $this->actingAs($admin)->post('/api/crm/leads/import', ['file' => $this->upload('l.csv', "phone\n919811100051\n")], ['Accept' => 'application/json'])->assertForbidden();
        $this->assertSame(0, CrmLead::where('account_id', $account->id)->count());
    }

    // ------------------------------------------------------------------ sample files

    public function test_sample_files_download_as_excel_and_csv(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        $admin = $this->member($account, 'admin');

        foreach (['leads' => 'phone', 'contacts' => 'phone'] as $module => $required) {
            $xlsx = $this->actingAs($admin)->get("/api/crm/{$module}/import-template")->assertOk()
                ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            $this->assertStringStartsWith('PK', $xlsx->getContent());
            $this->assertStringContainsString("crm-{$module}-import-sample.xlsx", (string) $xlsx->headers->get('Content-Disposition'));

            $csv = $this->actingAs($admin)->get("/api/crm/{$module}/import-template?format=csv")->assertOk();
            $this->assertStringContainsString("crm-{$module}-import-sample.csv", (string) $csv->headers->get('Content-Disposition'));
            $rows = $this->csv($csv);
            $this->assertContains($required, $rows[0]);
            $this->assertGreaterThanOrEqual(2, count($rows), 'header + at least one sample row');
        }

        // The sample itself imports cleanly.
        $sample = $this->actingAs($admin)->get('/api/crm/contacts/import-template?format=csv')->streamedContent();
        $this->actingAs($admin)->post('/api/crm/contacts/import', ['file' => $this->upload('sample.csv', $sample)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('created', 3)->assertJsonPath('failed', 0);
    }

    // ------------------------------------------------------------------ imports

    public function test_contact_import_creates_good_rows_reports_bad_ones_and_dedupes_by_phone(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        $admin = $this->member($account, 'admin');
        Contact::factory()->create(['account_id' => $account->id, 'name' => 'Curated Name', 'phone_number' => '919811100061', 'email' => null]);
        Contact::factory()->create(['account_id' => $account->id, 'name' => 'Already Full', 'phone_number' => '919811100064', 'email' => 'full@example.com']);

        $csv = "Phone,Name,Email,Designation,Preferred_Channel,Opted_Out\n"
            ."+91 98111 00062,New Person,new@example.com,Owner,whatsapp,no\n"   // line 2: created
            ."12,Bad Phone,,,,\n"                                              // line 3: failed
            ."919811100061,Other Name,filled@example.com,,,yes\n"              // line 4: duplicate → blanks filled, opted out
            ."919811100063,Bad Email,not-an-email,,,\n"                        // line 5: failed
            ."919811100064,Already Full,full@example.com,,,\n"                 // line 6: duplicate, nothing new → skipped
            ."919811100062,Repeat In File,,,,\n";                              // line 7: same as line 2, nothing new → skipped

        $res = $this->actingAs($admin)->post('/api/crm/contacts/import', ['file' => $this->upload('contacts.csv', $csv)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('skipped', 2)
            ->assertJsonPath('failed', 2)
            ->assertJsonPath('errors.0.line', 3)
            ->assertJsonPath('errors.1.line', 5);
        $this->assertStringContainsString('updated (blank fields filled, nothing overwritten)', $res->json('message'));

        $new = Contact::where('account_id', $account->id)->where('phone_number', '919811100062')->firstOrFail();
        $this->assertSame(['New Person', 'new@example.com', 'Owner', 'whatsapp'], [$new->name, $new->email, $new->designation, $new->preferred_channel]);
        $this->assertNull($new->opted_out_at);
        $this->assertNull($new->marketing_opt_in, 'an import never records marketing consent');

        $dup = Contact::where('account_id', $account->id)->where('phone_number', '919811100061')->firstOrFail();
        $this->assertSame('Curated Name', $dup->name, 'a curated name is never overwritten');
        $this->assertSame('filled@example.com', $dup->email, 'a blank email is filled');
        $this->assertNotNull($dup->opted_out_at, 'an import can opt a contact out');
        $this->assertSame(3, Contact::where('account_id', $account->id)->count(), 'two existing + one new: no duplicate contact');

        // Opt-out is one-way: a later "no" does not opt the contact back in.
        $this->actingAs($admin)->post('/api/crm/contacts/import', ['file' => $this->upload('c.csv', "phone,opted_out\n919811100061,no\n")], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('skipped', 1);
        $this->assertNotNull($dup->fresh()->opted_out_at);

        // Every row bad → 422 with the per-row errors.
        $this->actingAs($admin)->post('/api/crm/contacts/import', ['file' => $this->upload('c.csv', "phone\nabc\n")], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('failed', 1)->assertJsonPath('errors.0.line', 2);
        // No phone column → 422.
        $this->actingAs($admin)->post('/api/crm/contacts/import', ['file' => $this->upload('c.csv', "name\nAda\n")], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error_code', 'NO_PHONE_COLUMN');
    }

    public function test_lead_import_creates_good_rows_reports_bad_ones_and_skips_duplicates(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        $admin = $this->member($account, 'admin');
        $this->lead($account, '919811100071', 'Existing');

        $csv = "name,phone,email,company,requirement\n"
            ."Ravi,919811100072,ravi@example.com,Kumar Traders,2BHK\n"  // line 2: created
            ."Bad,12,,,\n"                                              // line 3: failed
            ."Existing again,919811100071,,,\n"                         // line 4: duplicate → skipped
            ."Meena,919811100073,nope,,\n";                             // line 5: failed (email)

        $this->actingAs($admin)->post('/api/crm/leads/import', ['file' => $this->upload('leads.csv', $csv)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('skipped', 1)
            ->assertJsonPath('failed', 2)
            ->assertJsonPath('errors.0.line', 3)
            ->assertJsonPath('errors.1.line', 5);

        $this->assertSame(2, CrmLead::where('account_id', $account->id)->count());
        $this->assertSame('Kumar Traders', CrmLead::where('account_id', $account->id)->where('company_name', 'Kumar Traders')->value('company_name'));
    }

    // ------------------------------------------------------------------ CSV injection

    public function test_a_formula_cell_is_exported_with_a_leading_apostrophe(): void
    {
        $account = $this->clientOn('meta_ads_crm');
        $admin = $this->member($account, 'admin');
        $this->lead($account, '919811100081', '=HYPERLINK("http://evil.example","click")');

        $rows = $this->csv($this->actingAs($admin)->get('/api/crm/leads/export')->assertOk());
        $this->assertSame('\'=HYPERLINK("http://evil.example","click")', $rows[1][1]);

        $contacts = $this->csv($this->actingAs($admin)->get('/api/crm/contacts/export')->assertOk());
        $this->assertSame('\'=HYPERLINK("http://evil.example","click")', $contacts[1][1]);
    }
}
