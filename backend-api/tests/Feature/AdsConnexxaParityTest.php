<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AdAttribution;
use App\Models\AdCampaign;
use App\Models\AdCampaignDailyMetric;
use App\Models\Capability;
use App\Models\Contact;
use App\Models\SocialAccount;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WhatsAppSession;
use App\Services\Ads\AdAttributionService;
use App\Services\Ads\AdsDashboardService;
use App\Services\Ads\MetaAdsService;
use Carbon\CarbonImmutable;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Ads, like Connexxa (2026-10-19): Click-to-WhatsApp welcome greeting + autofill message,
 * clicks / CTR / CPM / CPC, and "new vs existing" ad leads. The lead → CRM path is untouched
 * (covered by the existing CTWA / lead-ads tests).
 */
class AdsConnexxaParityTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);

        Http::fake(function (HttpRequest $request) {
            $n = ++$this->seq;
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/insights') => Http::response(['data' => [['spend' => '120.50', 'impressions' => '9000', 'clicks' => '75', 'actions' => []]]]),
                $request->method() === 'GET' && preg_match('#/act_\d+$#', $path) === 1 => Http::response(['account_status' => 1, 'spend_cap' => '0', 'amount_spent' => '0', 'currency' => 'INR', 'name' => 'Acme']),
                str_ends_with($path, '/campaigns') => Http::response(['id' => "CMP-{$n}"]),
                str_ends_with($path, '/adsets') => Http::response(['id' => "SET-{$n}"]),
                str_ends_with($path, '/adcreatives') => Http::response(['id' => "CR-{$n}"]),
                str_ends_with($path, '/ads') => Http::response(['id' => "AD-{$n}"]),
                default => Http::response(['success' => true]),
            };
        });
    }

    private function tenant(): Account
    {
        $account = Account::factory()->create(['allow_facebook' => true, 'allow_instagram' => true]);
        Subscription::factory()->create(['account_id' => $account->id]);
        foreach (['ads', 'social'] as $slug) {
            AccountEntitlement::firstOrCreate(['account_id' => $account->id, 'capability_id' => Capability::where('slug', $slug)->value('id')], ['source' => 'manual_grant']);
        }
        foreach (['meta_ad_account' => 'act_'.$account->id.'00', 'facebook_page' => 'page-'.$account->id] as $type => $id) {
            SocialAccount::create(['account_id' => $account->id, 'provider' => 'meta', 'asset_type' => $type, 'provider_id' => $id, 'name' => $type,
                'access_token' => 'EAA-token', 'health_status' => SocialAccount::HEALTH_CONNECTED]);
        }
        WhatsAppSession::create(['account_id' => $account->id, 'status' => 'connected', 'meta_phone_number_id' => '109800000001', 'meta_waba_id' => '123456789012345', 'meta_access_token' => 'EAAG_ads_parity_token_0123456789']);

        return $account->fresh();
    }

    private function user(Account $account): User
    {
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('social_marketer');

        return $user;
    }

    private function payload(string $objective, array $creative = []): array
    {
        return [
            'campaign_name' => 'Diwali', 'objective' => $objective, 'daily_budget' => 500,
            'targeting_specs' => ['countries' => ['IN'], 'age_min' => 18, 'age_max' => 45],
            'creative' => $creative + ['image_url' => null, 'headline' => 'Hi', 'primary_text' => 'Buy'] + ($objective === 'LEAD_GENERATION' ? ['link_url' => 'https://property.example.test/sai-crest', 'lead_gen_form_id' => '777000111'] : []),
        ];
    }

    /** @return array<string, mixed> */
    private function sentCreativeSpec(): array
    {
        $request = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->first(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/adcreatives'));
        $spec = $request->data()['object_story_spec'];

        return is_string($spec) ? json_decode($spec, true) : $spec;
    }

    // ------------------------------------------------------------------ welcome greeting + autofill

    public function test_a_click_to_whatsapp_ad_carries_the_welcome_greeting_and_autofill_message(): void
    {
        $account = $this->tenant();

        $this->actingAs($this->user($account))->postJson('/api/social/ads/launch', $this->payload('CLICK_TO_WHATSAPP', [
            'welcome_message' => 'Hi! How can we help you today?',
            'autofill_message' => 'I would like to know more.',
        ]))->assertCreated()
            ->assertJsonPath('data.launch_spec.creative.welcome_message', 'Hi! How can we help you today?');

        $welcome = json_decode($this->sentCreativeSpec()['link_data']['page_welcome_message'], true);
        $this->assertSame('VISUAL_EDITOR', $welcome['type']);
        $this->assertSame('autofill_message', $welcome['text_format']['customer_action_type']);
        $this->assertSame(['text' => 'Hi! How can we help you today?', 'autofill_message' => ['content' => 'I would like to know more.']], $welcome['text_format']['message']);
    }

    public function test_other_objectives_and_empty_texts_build_the_creative_exactly_as_before(): void
    {
        $account = $this->tenant();

        $this->actingAs($this->user($account))->postJson('/api/social/ads/launch', $this->payload('LEAD_GENERATION', ['welcome_message' => 'ignored']))->assertCreated();
        $this->assertArrayNotHasKey('page_welcome_message', $this->sentCreativeSpec()['link_data']);

        $this->assertNull(MetaAdsService::welcomeMessageSpec('CLICK_TO_WHATSAPP', ['welcome_message' => ' ', 'autofill_message' => '']));
    }

    public function test_the_welcome_texts_are_length_checked(): void
    {
        $account = $this->tenant();

        $this->actingAs($this->user($account))->postJson('/api/social/ads/launch', $this->payload('CLICK_TO_WHATSAPP', ['autofill_message' => str_repeat('x', 201)]))
            ->assertStatus(422)->assertJsonValidationErrors('creative.autofill_message');
    }

    // ------------------------------------------------------------------ clicks, CTR, CPM, CPC

    private function campaign(Account $account): AdCampaign
    {
        return AdCampaign::create([
            'account_id' => $account->id,
            'social_account_id' => SocialAccount::where('account_id', $account->id)->where('asset_type', 'meta_ad_account')->value('id'),
            'meta_campaign_id' => 'CMP-'.uniqid(), 'meta_adset_id' => 'SET-1', 'meta_ad_id' => 'AD-1',
            'name' => 'Diwali', 'objective' => 'CLICK_TO_WHATSAPP', 'status' => AdCampaign::STATUS_ACTIVE, 'daily_budget' => 500, 'currency' => 'INR',
        ]);
    }

    public function test_the_dashboard_reports_clicks_ctr_cpm_and_cpc(): void
    {
        $account = $this->tenant();
        $campaign = $this->campaign($account);
        AdCampaignDailyMetric::create(['account_id' => $account->id, 'ad_campaign_id' => $campaign->id, 'metric_date' => now()->subDay()->toDateString(), 'spend' => 300, 'impressions' => 20000, 'clicks' => 150, 'leads' => 5]);
        AdCampaignDailyMetric::create(['account_id' => $account->id, 'ad_campaign_id' => $campaign->id, 'metric_date' => now()->toDateString(), 'spend' => 100, 'impressions' => 5000, 'clicks' => 50, 'leads' => 2]);

        $d = app(AdsDashboardService::class)->dashboard($account->id, CarbonImmutable::now()->subDays(6), CarbonImmutable::now());

        $this->assertSame(['value' => 200, 'status' => 'available'], $d['spend']['clicks']);
        $this->assertSame(0.8, $d['spend']['ctr']['value']);    // 200 / 25,000 × 100
        $this->assertSame(16.0, $d['spend']['cpm']['value']);   // 400 / 25,000 × 1,000
        $this->assertSame(2.0, $d['spend']['cpc']['value']);    // 400 / 200
        $this->assertSame([200, 0.8, 16.0, 2.0], [$d['campaigns'][0]['clicks'], $d['campaigns'][0]['ctr'], $d['campaigns'][0]['cpm'], $d['campaigns'][0]['cpc']]);
    }

    public function test_days_stored_before_clicks_existed_give_no_click_ratios(): void
    {
        $account = $this->tenant();
        $campaign = $this->campaign($account);
        AdCampaignDailyMetric::create(['account_id' => $account->id, 'ad_campaign_id' => $campaign->id, 'metric_date' => now()->toDateString(), 'spend' => 100, 'impressions' => 5000, 'leads' => 2]);

        $d = app(AdsDashboardService::class)->dashboard($account->id, CarbonImmutable::now()->subDays(6), CarbonImmutable::now());

        $this->assertNull($d['spend']['clicks']['value']);
        $this->assertNull($d['spend']['ctr']['value']);
        $this->assertNull($d['spend']['cpc']['value']);
        $this->assertSame(20.0, $d['spend']['cpm']['value'], 'CPM needs only spend and impressions');
    }

    public function test_the_insights_check_stores_clicks(): void
    {
        $account = $this->tenant();
        $campaign = $this->campaign($account);

        $this->artisan('ads:check-performance-rules')->assertSuccessful();

        $this->assertSame(75, $campaign->fresh()->last_clicks);
        $this->assertSame(75, AdCampaignDailyMetric::where('ad_campaign_id', $campaign->id)->value('clicks'));
    }

    // ------------------------------------------------------------------ new vs existing ad leads

    public function test_an_ad_lead_is_marked_existing_only_when_the_contact_was_known_before_the_click(): void
    {
        $account = $this->tenant();
        $known = Contact::create(['account_id' => $account->id, 'phone_number' => '919800000001', 'name' => 'Known']);
        $known->forceFill(['created_at' => now()->subDays(3)])->save();
        // Created by this very lead's capture, seconds ago: still a new lead.
        Contact::create(['account_id' => $account->id, 'phone_number' => '919800000002', 'name' => 'Fresh']);

        $service = app(AdAttributionService::class);
        $referral = ['source_type' => 'ad', 'source_id' => '120200000001', 'ctwa_clid' => 'c1'];
        $existing = $service->recordReferral($account->id, AdAttribution::PROVIDER_META, AdAttribution::CHANNEL_WHATSAPP_CTWA, 'wamid.A', '+91 98000 00001', $referral);
        $fresh = $service->recordReferral($account->id, AdAttribution::PROVIDER_META, AdAttribution::CHANNEL_WHATSAPP_CTWA, 'wamid.B', '919800000002', $referral);
        $stranger = $service->recordReferral($account->id, AdAttribution::PROVIDER_META, AdAttribution::CHANNEL_WHATSAPP_CTWA, 'wamid.C', '919800000003', $referral);

        $this->assertTrue($existing->contact_existing);
        $this->assertFalse($fresh->contact_existing);
        $this->assertFalse($stranger->contact_existing);

        $d = app(AdsDashboardService::class)->dashboard($account->id, CarbonImmutable::now()->subDays(6), CarbonImmutable::now());
        $this->assertSame([2, 1], [$d['attribution']['new_contacts'], $d['attribution']['existing_contacts']]);
    }

    public function test_another_accounts_contact_never_counts_as_existing(): void
    {
        $account = $this->tenant();
        $other = Account::factory()->create();
        $c = Contact::create(['account_id' => $other->id, 'phone_number' => '919800000009', 'name' => 'Other']);
        $c->forceFill(['created_at' => now()->subYear()])->save();

        $row = app(AdAttributionService::class)->recordReferral($account->id, AdAttribution::PROVIDER_META, AdAttribution::CHANNEL_WHATSAPP_CTWA, 'wamid.X', '919800000009', ['source_type' => 'ad', 'source_id' => '1']);

        $this->assertFalse($row->contact_existing);
    }
}
