<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AdCampaign;
use App\Models\AdCampaignDailyMetric;
use App\Models\Capability;
use App\Models\Lead;
use App\Models\SocialAccount;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 2026-12-13 (owner: two ad accounts and two Pages connected; the launch always used the first):
 * the launch form chooses the ad account and the Facebook Page.
 */
class AdAssetPickerTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;
    private int $deliveryError = 0;
    private array $deliveryQueries = [];
    private array $historyRows = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);

        Http::fake(function (HttpRequest $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $n = ++$this->seq;
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            if (str_ends_with($path, '/12345/insights')) {
                return Http::response(['data' => $this->historyRows]);
            }
            if (($query['fields'] ?? '') === 'id,name,campaign{id,name},effective_status') {
                return Http::response(['data' => [
                    ['id' => '111', 'name' => 'Video', 'campaign' => ['id' => '90', 'name' => 'School']],
                    ['id' => '222', 'name' => 'Image', 'campaign' => ['id' => '90', 'name' => 'School']],
                ]]);
            }
            if (($query['fields'] ?? '') === 'business{id}') {
                return Http::response(['business' => ['id' => '99']]);
            }
            if (str_ends_with($path, '/99/ad_studies')) {
                return Http::response(['id' => '1234']);
            }
            if (str_ends_with($path, '/1234/objectives')) {
                return Http::response(['data' => [['id' => '4321']]]);
            }
            if (str_ends_with($path, '/4321')) {
                return Http::response(['results' => ['high_performer_ids' => ['222']]]);
            }
            if (str_ends_with($path, '/120252625572270544')) {
                $this->assertSame('GET', $request->method());
                $this->deliveryQueries[] = $query;
                if ($this->deliveryError) {
                    return Http::response(['error' => ['code' => 200, 'message' => 'EAA-token']], 403);
                }
                if (str_contains($query['fields'], 'issues_info')) {
                    return Http::response(['error' => ['code' => 100]], 400);
                }
                return Http::response(['effective_status' => 'ACTIVE', 'insights' => ['data' => [[
                    'spend' => '72.50', 'impressions' => '900', 'date_start' => '2026-12-15',
                    'actions' => [['action_type' => 'lead', 'value' => '2'], ['action_type' => 'onsite_conversion.lead_grouped', 'value' => '2']],
                ]]]]);
            }
            if (($query['fields'] ?? '') === 'opportunity_score') {
                return Http::response(['opportunity_score' => str_contains($path, 'SECOND') ? 52 : 0]);
            }
            if (str_ends_with($path, '/recommendations')) {
                return str_contains($path, 'SECOND') ? Http::response(['data' => [['recommendations' => [
                    ['content' => ['title' => 'Try music', 'description' => 'Preview the creative', 'opportunity_score_lift' => 2], 'url' => 'secret'],
                ]]]]) : Http::response(['error' => ['message' => 'secret']], 403);
            }
            if (isset($query['ids'])) {
                $this->assertSame('GET', $request->method());
                $this->deliveryQueries[] = $query;
                if ($this->deliveryError && ($this->deliveryError !== 400 || $query['fields'] !== 'effective_status')) {
                    return Http::response(['error' => ['message' => 'EAA-token']], $this->deliveryError);
                }
                return Http::response(array_fill_keys(explode(',', $query['ids']), [
                    'effective_status' => 'PENDING_REVIEW',
                    'issues_info' => [['error_message' => 'Verify your phone'], ['error_message' => 'access_token=secret']],
                    'ad_review_feedback' => ['global' => ['policy' => 'Check creative']],
                    'insights' => ['data' => [['impressions' => '18', 'date_start' => '2026-12-15']]],
                ]));
            }

            return match (true) {
                str_ends_with($path, '/leadgen_forms') && $request->method() === 'POST' => Http::response(['id' => '45678012345678910']),
                str_ends_with($path, '/adimages') => Http::response(['data' => [['name' => 'Flat', 'hash' => str_repeat('a', 32), 'token' => 'secret']]]),
                str_contains($path, '/PAGE-PR-') && isset($query['fields']) && str_contains($query['fields'], 'leadgen_tos_accepted')
                    => Http::response(['leadgen_tos_accepted' => true, 'has_whatsapp_business_number' => false, 'access_token' => 'secret']),
                str_ends_with($path, '/campaigns') => Http::response(['id' => "CMP-{$n}"]),
                str_ends_with($path, '/adsets') => Http::response(['id' => "SET-{$n}"]),
                str_ends_with($path, '/advideos') => Http::response(['id' => "VID-{$n}"]),
                str_ends_with($path, '/adcreatives') => Http::response(['id' => "CR-{$n}"]),
                str_ends_with($path, '/ads') => Http::response(['id' => "AD-{$n}"]),
                str_ends_with($path, '/leadgen_forms') => Http::response(['data' => [['id' => '555', 'name' => 'Form of '.$path, 'status' => 'ACTIVE']]]),
                (bool) preg_match('#/act_\w+$#', $path) => Http::response(['account_status' => 1, 'currency' => 'INR', 'spend_cap' => '0', 'amount_spent' => '0', 'name' => $path]),
                default => Http::response(['success' => true]),
            };
        });
    }

    /** @return array{0: Account, 1: array<string, SocialAccount>} */
    private function tenant(): array
    {
        $account = Account::factory()->create(['allow_facebook' => true, 'allow_instagram' => true]);
        Subscription::factory()->create(['account_id' => $account->id]);
        foreach (['ads', 'social'] as $slug) {
            AccountEntitlement::firstOrCreate(['account_id' => $account->id, 'capability_id' => Capability::where('slug', $slug)->value('id')], ['source' => 'manual_grant']);
        }
        $assets = [];
        foreach ([
            'ad1' => ['meta_ad_account', 'act_FIRST', 'Surendra Prajapati', null],
            'ad2' => ['meta_ad_account', 'act_SECOND', 'KGF', null],
            'page1' => ['facebook_page', 'PAGE-SANTOSH', 'Santosh Interior', null],
            'page2' => ['facebook_page', 'PAGE-PR', 'PR Property', null],
            'ig1' => ['instagram', 'IG-SANTOSH', 'santosh_ig', ['linked_page_id' => 'PAGE-SANTOSH']],
            'ig2' => ['instagram', 'IG-PR', 'pr_ig', ['linked_page_id' => 'PAGE-PR']],
        ] as $key => [$type, $id, $name, $metadata]) {
            $assets[$key] = SocialAccount::create(['account_id' => $account->id, 'provider' => 'meta', 'asset_type' => $type, 'provider_id' => $id.'-'.$account->id,
                'name' => $name, 'access_token' => 'EAA-token', 'health_status' => SocialAccount::HEALTH_CONNECTED,
                'metadata' => $metadata ? ['linked_page_id' => $metadata['linked_page_id'].'-'.$account->id] : null]);
        }

        return [$account->fresh(), $assets];
    }

    public function test_paused_history_replaces_partial_days_without_changing_guard_or_other_tenants(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 17)->setTime(14, 0));
        [$account, $assets] = $this->tenant();
        [$other, $otherAssets] = $this->tenant();
        $make = fn ($owner, $asset, $id) => AdCampaign::create([
            'account_id' => $owner->id, 'social_account_id' => $asset->id, 'meta_campaign_id' => $id,
            'name' => 'Test campaign', 'objective' => 'LEAD_GENERATION', 'status' => 'PAUSED',
            'currency' => 'INR', 'daily_budget' => 100, 'last_spend' => 0, 'last_leads' => 0,
        ]);
        $campaign = $make($account, $assets['ad2'], '12345');
        $make($other, $otherAssets['ad1'], '67890');
        AdCampaignDailyMetric::create([
            'account_id' => $account->id, 'ad_campaign_id' => $campaign->id, 'metric_date' => '2026-12-15',
            'spend' => 25.65, 'impressions' => 205, 'leads' => 0,
        ]);
        $day = fn ($date, $spend, $impressions, $leads) => [
            'date_start' => $date, 'campaign_id' => '12345', 'spend' => $spend, 'impressions' => $impressions,
            'clicks' => '12', 'actions' => [['action_type' => 'lead', 'value' => $leads + 1],
                ['action_type' => 'onsite_conversion.lead_grouped', 'value' => $leads]],
        ];
        $this->historyRows = [$day('2026-12-15', '101.46', 886, 14), $day('2026-12-16', '25.65', 205, 3)];
        $this->actingAs($this->user($account));
        $path = '/api/social/ads/dashboard';
        foreach (range(1, 2) as $i) {
            $this->postJson($path.'/sync', ['range' => 'previous30'])->assertOk()
                ->assertJsonPath('data.days', 2)->assertJsonPath('data.failed', 0);
        }
        Http::assertSentCount(2);
        Http::assertSent(function (HttpRequest $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            return $request->method() === 'GET' && $query['time_increment'] === '1'
                && json_decode($query['time_range'], true) === ['since' => '2026-11-17', 'until' => '2026-12-16'];
        });
        $this->historyRows = [$day('2026-12-15', '0', 0, 0), $day('2026-11-16', '1', 1, 1)];
        $this->postJson($path.'/sync', ['range' => 'previous30'])->assertOk()->assertJsonPath('data.failed', 1);
        $this->assertDatabaseCount('ad_campaign_daily_metrics', 2);
        $this->getJson($path.'?range=previous30')->assertOk()
            ->assertJsonPath('data.spend.total.value', 127.11)->assertJsonPath('data.spend.meta_leads', 17)
            ->assertJsonPath('data.spend.meta_cpl', 7.48)->assertJsonPath('data.spend.impressions.value', 1091)
            ->assertJsonPath('data.campaigns.0.meta_cpl', 7.48)->assertJsonPath('data.attribution.leads', 0);
        $this->getJson('/api/social/ads')->assertOk()->assertJsonPath('data.0.report.spend', 127.11)
            ->assertJsonPath('data.0.report.leads', 17)->assertJsonPath('data.0.report.impressions', 1091);
        $this->assertSame('PAUSED', $campaign->refresh()->status);
        $this->assertEquals(0, $campaign->last_spend);
        $this->assertEquals(100, $campaign->daily_budget);
    }

    public function test_hourly_history_can_refresh_a_paused_campaign_without_a_guard_check(): void
    {
        [$account, $assets] = $this->tenant();
        $campaign = AdCampaign::create([
            'account_id' => $account->id, 'social_account_id' => $assets['ad2']->id, 'meta_campaign_id' => '12345',
            'name' => 'Paused store', 'objective' => 'LEAD_GENERATION', 'status' => 'PAUSED', 'daily_budget' => 100,
        ]);
        $this->historyRows = [[
            'campaign_id' => '12345', 'date_start' => now()->subDay()->toDateString(),
            'spend' => '8.50', 'clicks' => '1', 'impressions' => '100',
        ]];
        $this->artisan('ads:sync-history')->assertSuccessful();
        $this->assertDatabaseHas('ad_campaign_daily_metrics', ['ad_campaign_id' => $campaign->id, 'spend' => 8.5, 'leads' => 0]);
        $this->assertNull($campaign->refresh()->last_checked_at);
        Http::assertSentCount(1);
    }

    private function user(Account $account): User
    {
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('social_marketer');

        return $user;
    }

    public function test_landing_publication_is_idempotent_public_escaped_and_independent_of_launch(): void
    {
        [$account, $assets] = $this->tenant();
        $user = $this->user($account);
        $path = 'social-media/'.$account->id.'/cover.jpg';
        Storage::fake(config('social.media.disk', 'public'))->put($path, 'image');
        $data = [
            'facebook_page_id' => $assets['page2']->id,
            'headline' => 'Sai Crest <script>alert(1)</script>',
            'primary_text' => 'Visit Kamothe',
            'whatsapp' => '919999999999',
            'media_url' => url('/api/media/social/'.$path),
            'campaign_name' => 'PRIVATE-CAMPAIGN',
            'daily_budget' => 100,
        ];
        $base = '/api/social/ads/landing-pages';
        $this->postJson($base, $data)->assertUnauthorized();
        $landing = $this->actingAs($user)->postJson($base, $data)->assertCreated()->json('data');
        $this->postJson($base, $data)->assertOk()->assertJsonPath('data.url', $landing['url']);
        $this->postJson($base, ['headline' => 'Edited headline'] + $data)->assertCreated();
        $this->assertDatabaseCount('ad_landing_pages', 2);
        $this->assertDatabaseCount('ad_campaigns', 0);
        Http::assertNothingSent();
        $this->app['auth']->forgetGuards();
        $this->get($landing['url'])->assertOk()->assertSee('PR Property')->assertSee('Visit Kamothe')
            ->assertSee($data['media_url'])->assertSee('wa.me/919999999999')->assertSee('&lt;script&gt;', false)
            ->assertDontSee('<script>', false)->assertDontSee('PRIVATE-CAMPAIGN')->assertDontSee('EAA-token')
            ->assertDontSee('Edited headline');

        $this->actingAs($user)->postJson('/api/social/ads/launch', $this->payload([
            'facebook_page_id' => $assets['page2']->id, 'creative' => ['link_url' => $landing['url']],
        ]))->assertCreated();
        $story = json_decode($this->posts('/adcreatives')[0]->data()['object_story_spec'], true);
        $this->assertSame($landing['url'], $story['link_data']['link']);
        $this->assertSame('555', $story['link_data']['call_to_action']['value']['lead_gen_form_id']);
    }

    public function test_landing_pages_and_media_are_tenant_scoped_and_can_be_unpublished(): void
    {
        [$account, $assets] = $this->tenant();
        [$other, $otherAssets] = $this->tenant();
        $user = $this->user($account);
        $base = '/api/social/ads/landing-pages';
        $data = ['facebook_page_id' => $assets['page2']->id, 'headline' => 'Hello', 'primary_text' => 'More information'];
        $this->actingAs($user)->postJson($base, ['facebook_page_id' => $otherAssets['page1']->id] + $data)->assertNotFound();
        $this->postJson($base, ['media_url' => url('/api/media/social/social-media/'.$other->id.'/test.jpg')] + $data)
            ->assertJsonValidationErrors('media_url');
        $this->postJson($base, ['media_url' => 'https://example.test/tracking.png'] + $data)->assertJsonValidationErrors('media_url');
        $landing = $this->postJson($base, $data)->assertCreated()->json('data');
        $this->get($landing['url'])->assertOk()->assertSee('facebook.com/PAGE-PR')->assertDontSee('wa.me');
        $this->actingAs($this->user($other))->getJson($base)->assertJsonCount(0, 'data');
        $this->deleteJson($base.'/'.$landing['id'])->assertNotFound();
        $this->actingAs($user)->getJson($base)->assertJsonPath('data.0.url', $landing['url']);
        $this->deleteJson($base.'/'.$landing['id'])->assertNoContent();
        $this->get($landing['url'])->assertNotFound();
        $this->postJson('/api/social/ads/launch', $this->payload(['creative' => ['link_url' => $landing['url']]]))
            ->assertJsonValidationErrors('creative.link_url');
        Http::assertNothingSent();
    }

    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'campaign_name' => 'Sai Crest', 'objective' => 'LEAD_GENERATION', 'daily_budget' => 99,
            'targeting_specs' => ['countries' => ['IN'], 'age_min' => 25, 'age_max' => 50],
            'creative' => ['image_url' => null, 'headline' => 'Hi', 'primary_text' => 'Buy', 'link_url' => 'https://property.example.test/sai-crest', 'lead_gen_form_id' => '555'],
        ], $overrides);
    }

    /** @return list<HttpRequest> */
    private function posts(string $suffix): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), $suffix))
            ->values()->all();
    }

    public function test_the_assets_list_offers_every_connected_ad_account_and_page_without_tokens(): void
    {
        [$account, $assets] = $this->tenant();

        $response = $this->actingAs($this->user($account))->getJson('/api/social/ads/assets')->assertOk();

        $response->assertJsonPath('data.ad_accounts.*.name', ['Surendra Prajapati', 'KGF'])
            ->assertJsonPath('data.instagram.1.linked_page_id', $assets['page2']->provider_id)
            ->assertJsonPath('data.instagram.1.connected', true)
            ->assertJsonPath('data.whatsapp_configured', false)
            ->assertJsonPath('data.pages.*.name', ['Santosh Interior', 'PR Property'])
            ->assertJsonPath('data.ad_accounts.1.id', $assets['ad2']->id);
        $this->assertStringNotContainsString('EAA-token', $response->getContent());
    }

    public function test_launcher_reports_only_matched_instant_leads_even_before_guard_sync_or_during_meta_failure(): void
    {
        [$account, $assets] = $this->tenant();
        [$other] = $this->tenant();
        $this->actingAs($this->user($account));
        $base = '/api/social/ads';
        $id = $this->postJson($base.'/launch', $this->payload(['ad_account_id' => $assets['ad2']->id]))->assertCreated()->json('data.id');
        $ad = AdCampaign::findOrFail($id);
        $metaId = '120252625572270544';
        $ad->update(['meta_ad_id' => $metaId]);
        foreach ([[$account, $metaId], [$other, $metaId], [$account, 'unrelated'], [$account, $metaId], [$account, null]] as $i => [$owner, $source]) {
            Lead::create(['account_id' => $owner->id, 'provider' => 'meta', 'provider_lead_id' => "submission-$i",
                'ad_id' => $source, 'form_id' => 'same-form']);
        }
        $this->getJson($base)->assertOk()->assertJsonPath('data.0.crm_leads', 2)
            ->assertJsonPath('data.0.ad_account_id', $assets['ad2']->id)->assertJsonPath('data.0.last_checked_at', null);
        $path = $base.'/delivery?ids='.$id;
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.crm_leads', 2)
            ->assertJsonPath('data.0.snapshot.spend', 72.5)->assertJsonPath('data.0.snapshot.leads', 2)
            ->assertJsonPath('data.0.snapshot.impressions', 900)->assertJsonPath('data.0.error', null);
        $this->assertCount(2, $this->deliveryQueries);
        Lead::create(['account_id' => $account->id, 'provider' => 'meta', 'provider_lead_id' => 'later', 'ad_id' => $metaId]);
        $this->getJson($path)->assertJsonPath('data.0.crm_leads', 3);
        $this->travel(61)->seconds();
        $this->deliveryError = 403;
        $this->getJson($path)->assertJsonPath('data.0.error', 'permission')->assertJsonPath('data.0.crm_leads', 3)
            ->assertJsonPath('data.0.snapshot.spend', 72.5)->assertDontSee('EAA-token');
        $this->assertNull($ad->fresh()->last_checked_at);
        $this->assertSame('ACTIVE', $ad->fresh()->status);
        $duplicate = $ad->replicate(['meta_campaign_id', 'launch_request_id']);
        $duplicate->meta_campaign_id = 'another';
        $duplicate->save();
        $this->getJson($path)->assertJsonPath('data.0.crm_leads', null);
    }

    public function test_delivery_reads_only_own_ads_and_keeps_the_last_check_on_failure(): void
    {
        [$account] = $this->tenant();
        [$other] = $this->tenant();
        $otherId = $this->actingAs($this->user($other))->postJson('/api/social/ads/launch', $this->payload())->assertCreated()->json('data.id');
        $id = $this->actingAs($this->user($account))->postJson('/api/social/ads/launch', $this->payload())->assertCreated()->json('data.id');
        $ad = AdCampaign::findOrFail($id);
        $path = "/api/social/ads/delivery?ids=$id,$otherId";
        $this->getJson('/api/social/ads/delivery?ids=act_1')->assertUnprocessable();
        $first = $this->getJson($path)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.snapshot.status', 'PENDING_REVIEW')
            ->assertJsonPath('data.0.snapshot.issues', ['Verify your phone', 'Check creative'])
            ->assertJsonPath('data.0.snapshot.impressions', 18)
            ->assertJsonPath('data.0.error', null);
        $this->assertSame($ad->meta_ad_id, $this->deliveryQueries[0]['ids']);
        $this->getJson($path)->assertOk();
        $this->assertCount(1, $this->deliveryQueries);
        $this->travel(61)->seconds();
        $this->deliveryError = 500;
        $failed = $this->getJson($path)->assertOk()->assertJsonPath('data.0.error', 'unavailable')
            ->assertJsonPath('data.0.snapshot', $first->json('data.0.snapshot'));
        $this->assertStringNotContainsString('EAA-token', $failed->getContent());
        $this->deliveryError = 400;
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.error', null);
        $this->assertSame('effective_status', end($this->deliveryQueries)['fields']);
        $this->assertSame('ACTIVE', $ad->fresh()->status);
        $this->assertCount(2, $this->posts('/ads'));
    }

    public function test_an_explicit_instagram_identity_must_match_the_page_and_tenant(): void
    {
        [$account, $assets] = $this->tenant();
        [, $other] = $this->tenant();
        $this->actingAs($this->user($account));
        foreach ([$assets['ig2'], $other['ig1']] as $ig) {
            $this->postJson('/api/social/ads/launch', $this->payload(['instagram_account_id' => $ig->id]))->assertStatus(422);
        }
        $this->assertCount(0, $this->posts('/campaigns'));
        $this->postJson('/api/social/ads/launch', $this->payload(['instagram_account_id' => $assets['ig1']->id]))->assertCreated();
        $this->assertSame($assets['ig1']->id, AdCampaign::first()->launch_spec['instagram_account_id']);
    }

    public function test_page_setup_only_exposes_boolean_checks_for_the_selected_tenant_page(): void
    {
        [$account, $assets] = $this->tenant();
        [, $other] = $this->tenant();
        $this->actingAs($this->user($account));
        $path = '/api/social/ads/page-setup?facebook_page_id=';
        $this->getJson($path.$other['page2']->id)->assertNotFound();
        $this->getJson($path.$assets['ad1']->id)->assertNotFound();
        Http::assertNothingSent();
        $this->getJson($path.$assets['page2']->id)->assertOk()->assertExactJson(['data' => [
            'leadgen_tos_accepted' => true, 'has_whatsapp_business_number' => false,
        ]]);
        $this->getJson($path.$assets['page1']->id)->assertOk()->assertJsonPath('data.leadgen_tos_accepted', null);
    }

    public function test_opportunities_are_account_scoped_read_only_cached_and_allow_partial_access(): void
    {
        [$account, $assets] = $this->tenant();
        [, $other] = $this->tenant();
        $this->actingAs($this->user($account));
        $path = '/api/social/ads/opportunities?ad_account_id=';
        $this->getJson($path.$other['ad2']->id)->assertNotFound();
        $this->getJson($path.$assets['page2']->id)->assertNotFound();
        Http::assertNothingSent();
        $this->getJson($path.$assets['ad2']->id)->assertOk()->assertJsonPath('data.score', 52)
            ->assertJsonPath('data.suggestions.0.points', 2)->assertJsonPath('data.suggestions.0.title', 'Try music')->assertDontSee('secret');
        $this->getJson($path.$assets['ad2']->id)->assertOk();
        Http::assertSentCount(2);
        $this->getJson($path.$assets['ad2']->id.'&refresh=1')->assertOk();
        Http::assertSentCount(4);
        $this->getJson($path.$assets['ad1']->id)->assertOk()->assertJsonPath('data.score', 0)
            ->assertJsonPath('data.suggestions', null)->assertDontSee('secret');
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_library_is_read_only_scoped_and_paid_test_is_explicit_and_not_replayed(): void
    {
        [$account, $assets] = $this->tenant();
        [, $other] = $this->tenant();
        $this->actingAs($this->user($account));
        $base = '/api/social/ads/library';
        $input = ['ad_account_id' => $assets['ad2']->id];
        $this->postJson($base.'/import', ['ad_account_id' => $other['ad2']->id])->assertNotFound();
        $this->postJson($base.'/import', $input)->assertOk()->assertJsonPath('synced', 2);
        $this->postJson($base.'/import', $input)->assertOk();
        $this->getJson($base.'?'.http_build_query($input))->assertOk()->assertJsonCount(2, 'ads.data');
        $this->assertDatabaseCount('ad_campaigns', 0);
        $study = $input + ['name' => 'Demo', 'start' => time()+3600, 'end' => time()+86400, 'percent' => 20, 'ads' => ['111', '222']];
        $this->postJson($base.'/studies', $study)->assertUnprocessable();
        $study['confirm'] = true;
        $this->postJson($base.'/studies', ['ads' => ['111', '333']] + $study)->assertUnprocessable();
        $this->postJson($base.'/studies', $study)->assertCreated();
        $this->postJson($base.'/studies', $study)->assertStatus(409);
        $this->assertCount(1, $this->posts('/99/ad_studies'));
        $this->assertSame(['222'], $this->posts('/99/ad_studies')[0]->data()['cells'][1]['ads']);
        $id = \Illuminate\Support\Facades\DB::table('meta_creative_tests')->value('id');
        $this->getJson($base.'/studies/'.$id.'?'.http_build_query($input))->assertJsonPath('high_performers', ['222']);
    }

    public function test_business_form_fields_consent_and_completion_actions_are_validated(): void
    {
        [$account, $assets] = $this->tenant();
        $this->actingAs($this->user($account));
        $path = '/api/social/ads/lead-forms';
        $input = ['name' => 'Consultation', 'locale' => 'EN_GB', 'mode' => 'volume', 'email' => 'none', 'otp' => 'NOT_ENABLED',
            'publish' => true, 'privacy_url' => 'https://example.org/privacy', 'facebook_page_id' => $assets['page1']->id,
            'consent' => ['notice' => 'Call about my request.', 'checkbox' => 'Call me', 'required' => false]];
        $this->postJson($path, $input + ['extra_fields' => ['DOB']])->assertUnprocessable();
        $this->postJson($path, $input + ['completion' => 'BOOK_ON_WEBSITE'])->assertUnprocessable();
        $this->postJson($path, $input + ['completion' => 'CALL_BUSINESS'])->assertUnprocessable();
        Http::assertNothingSent();
        $this->postJson($path, $input + ['extra_fields' => ['COMPANY_NAME', 'JOB_TITLE'], 'completion' => 'CALL_BUSINESS',
            'questions' => [['label' => 'Course', 'conditional_questions_group_id' => '1234']],
            'business_phone' => '+12025550123'])->assertCreated();
        $body = $this->posts('/leadgen_forms')[0]->data();
        $this->assertSame('1234', $body['questions'][4]['conditional_questions_group_id']);
        $this->assertSame('COMPANY_NAME', $body['questions'][2]['type']);
        $this->assertFalse($body['custom_disclaimer']['checkboxes'][0]['is_checked_by_default']);
        $this->assertSame('+12025550123', $body['thank_you_page']['business_phone_number']);
    }

    public function test_form_publication_requires_confirmation_one_owned_page_and_does_not_launch(): void
    {
        [$account, $assets] = $this->tenant();
        [, $other] = $this->tenant();
        $this->actingAs($this->user($account));
        $path = '/api/social/ads/lead-forms';
        $input = ['name' => 'Site visit', 'locale' => 'HI_IN', 'mode' => 'quality', 'email' => 'work', 'otp' => 'OTP_OPTIONAL',
            'intro' => 'Visit', 'description' => 'Get details', 'privacy_url' => 'https://example.org/privacy',
            'questions' => [['label' => 'When?', 'options' => ['Soon', 'Later']]], 'facebook_page_id' => $assets['page2']->id];
        $this->postJson($path, $input)->assertUnprocessable();
        $input['publish'] = true;
        $this->postJson($path, array_replace($input, ['facebook_page_id' => $other['page2']->id]))->assertNotFound();
        $this->postJson($path, array_replace($input, ['privacy_url' => 'javascript:alert(1)']))->assertUnprocessable();
        Http::assertNothingSent();
        $this->postJson($path, $input)->assertCreated()->assertJsonPath('data.id', '45678012345678910');
        $this->postJson($path, $input)->assertOk();
        $requests = $this->posts('/leadgen_forms');
        $this->assertCount(1, $requests);
        $this->assertStringContainsString($assets['page2']->provider_id, $requests[0]->url());
        $body = $requests[0]->data();
        $this->assertSame('phone_number', $body['questions'][1]['key']);
        $this->assertSame('Soon', $body['questions'][3]['options'][0]['value']);
        $this->assertTrue($body['is_optimized_for_quality']);
        $this->assertTrue($body['should_enforce_work_email']);
        $this->assertDatabaseCount('ad_campaigns', 0);
    }

    public function test_an_advertiser_can_publish_its_own_privacy_text_as_an_escaped_standalone_page(): void
    {
        [$account, $assets] = $this->tenant();
        $data = ['kind' => 'privacy', 'facebook_page_id' => $assets['page2']->id, 'headline' => 'Privacy policy',
            'primary_text' => "Our terms\n<script>unsafe()</script>"];
        $link = $this->actingAs($this->user($account))->postJson('/api/social/ads/landing-pages', $data)->assertCreated()->json('data.url');
        $this->get($link)->assertOk()->assertSee('Our terms')->assertSee('PR Property')
            ->assertDontSee('<script>unsafe()', false)->assertDontSee('Visit our Facebook Page');
        Http::assertNothingSent();
    }

    public function test_creative_library_is_owned_and_never_returns_provider_secrets(): void
    {
        [$account, $assets] = $this->tenant();
        [, $other] = $this->tenant();
        $this->actingAs($this->user($account));
        $path = '/api/social/ads/creative-assets?kind=adimages&connection=';
        $this->getJson($path.$other['ad1']->id)->assertNotFound();
        $this->getJson($path.$assets['page2']->id)->assertNotFound();
        Http::assertNothingSent();
        $this->getJson($path.$assets['ad2']->id)->assertOk()->assertExactJson(['data' => [['name' => 'Flat', 'id' => str_repeat('a', 32)]]]);
    }

    public function test_new_objectives_and_formats_generate_distinct_meta_requests(): void
    {
        [$account, $assets] = $this->tenant();
        $this->actingAs($this->user($account));
        $launch = function ($objective, $creative) {
            $this->postJson('/api/social/ads/launch', $this->payload(['objective' => $objective, 'creative' => $creative + ['lead_gen_form_id' => null]]))->assertCreated();
        };
        $launch('APP_PROMOTION', ['application_id' => '123', 'link_url' => 'https://play.google.com/store/apps/details?id=org.example',
            'format' => 'flexible', 'assets' => ['image:'.str_repeat('a', 32), 'video:987']]);
        $this->assertSame('OUTCOME_APP_PROMOTION', $this->posts('/campaigns')[0]->data()['objective']);
        $set = $this->posts('/adsets')[0]->data();
        $this->assertSame('APP_INSTALLS', $set['optimization_goal']);
        $this->assertSame(['Android'], json_decode($set['targeting'], true)['user_os']);
        $this->assertSame('123', json_decode($set['promoted_object'], true)['application_id']);
        $this->assertSame('987', json_decode($this->posts('/ads')[0]->data()['creative_asset_groups_spec'], true)['groups'][0]['videos'][0]['video_id']);
        $launch('ENGAGEMENT', ['format' => 'post', 'post_id' => '654']);
        $this->assertSame($assets['page1']->provider_id.'_654', $this->posts('/adcreatives')[0]->data()['object_story_id']);
        $launch('VIDEO_VIEWS', ['format' => 'slideshow', 'image_url' => 'https://example.org/cover.jpg', 'video_url' => 'https://example.org/slides.mp4']);
        $this->assertSame('THRUPLAY', $this->posts('/adsets')[2]->data()['optimization_goal']);
        $launch('TRAFFIC', ['format' => 'carousel', 'cards' => [
            ['headline' => 'One', 'image_url' => 'https://example.org/1.jpg'], ['headline' => 'Two', 'image_url' => 'https://example.org/2.jpg'],
        ]]);
        $launch('TRAFFIC', ['format' => 'collection', 'canvas_id' => '777', 'elements' => ['1', '2', '3', '4'], 'image_url' => 'https://example.org/1.jpg', 'link_url' => null]);
        $launch('TRAFFIC', ['format' => 'catalog', 'canvas_id' => '778', 'link_url' => null]);
        $launch('AWARENESS', ['format' => 'experience', 'canvas_id' => '779', 'image_url' => 'https://example.org/2.jpg']);
        $posts = $this->posts('/adcreatives');
        $link = fn ($i) => json_decode($posts[$i]->data()['object_story_spec'], true)['link_data'];
        $this->assertCount(2, $link(2)['child_attachments']);
        $this->assertCount(4, $link(3)['collection_thumbnails']);
        $this->assertSame('SHARE', $posts[4]->data()['object_type']);
        $this->assertSame('https://fb.com/canvas_doc/779', $link(5)['link']);
    }

    public function test_bad_creative_combinations_stop_before_any_meta_write(): void
    {
        [$account] = $this->tenant();
        $this->actingAs($this->user($account));
        foreach ([
            ['objective' => 'APP_PROMOTION', 'creative' => ['application_id' => '123', 'link_url' => 'https://play.google.com.fake.org/store/apps/details?id=test.example']],
            ['objective' => 'VIDEO_VIEWS'], ['creative' => ['format' => 'carousel', 'cards' => []]],
            ['creative' => ['format' => 'post', 'post_id' => '123']],
            ['creative' => ['format' => 'collection', 'canvas_id' => '123']],
        ] as $bad) {
            $this->postJson('/api/social/ads/launch', $this->payload($bad))->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    public function test_a_lead_ad_requires_an_external_url_before_any_meta_write(): void
    {
        [$account] = $this->tenant();
        $this->actingAs($this->user($account));
        foreach ([null, 'https://www.facebook.com/page', 'https://fb.me/abc', 'https://instagram.com/page'] as $url) {
            $this->postJson('/api/social/ads/launch', $this->payload(['creative' => ['link_url' => $url]]))
                ->assertStatus(422)->assertJsonValidationErrors('creative.link_url');
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('ad_campaigns', 0);
    }

    public function test_a_launch_runs_on_the_chosen_ad_account_page_and_the_instagram_linked_to_that_page(): void
    {
        [$account, $assets] = $this->tenant();

        $id = $this->actingAs($this->user($account))->postJson('/api/social/ads/launch', $this->payload([
            'ad_account_id' => $assets['ad2']->id, 'facebook_page_id' => $assets['page2']->id,
        ]))->assertCreated()->json('data.id');

        $campaign = AdCampaign::find($id);
        $this->assertSame($assets['ad2']->id, $campaign->social_account_id);
        $this->assertSame($assets['page2']->id, $campaign->launch_spec['facebook_page_id']);
        $this->assertSame($assets['ad2']->id, $campaign->launch_spec['ad_account_id']);

        $this->assertStringContainsString('/act_SECOND-', $this->posts('/campaigns')[0]->url());
        $this->assertSame('ON_AD', $this->posts('/adsets')[0]->data()['destination_type']);
        $story = json_decode((string) $this->posts('/adcreatives')[0]->data()['object_story_spec'], true);
        $this->assertSame('https://property.example.test/sai-crest', $story['link_data']['link']);
        $this->assertSame('555', $story['link_data']['call_to_action']['value']['lead_gen_form_id']);
        $this->assertSame($assets['page2']->provider_id, $story['page_id']);
        $this->assertSame($assets['ig2']->provider_id, $story['instagram_user_id'] ?? $story['instagram_actor_id'] ?? null);
    }

    public function test_lead_video_cta_includes_the_external_url_and_instant_form(): void
    {
        [$account] = $this->tenant();
        $this->actingAs($this->user($account))->postJson('/api/social/ads/launch', $this->payload([
            'creative' => ['video_url' => 'https://property.example.test/video.mp4', 'image_url' => 'https://property.example.test/cover.jpg'],
        ]))->assertCreated();

        $story = json_decode((string) $this->posts('/adcreatives')[0]->data()['object_story_spec'], true);
        $value = $story['video_data']['call_to_action']['value'];
        $this->assertSame('https://property.example.test/sai-crest', $value['link']);
        $this->assertSame('555', $value['lead_gen_form_id']);
    }

    public function test_without_a_choice_the_first_connected_ad_account_and_page_are_used_as_before(): void
    {
        [$account, $assets] = $this->tenant();

        $id = $this->actingAs($this->user($account))->postJson('/api/social/ads/launch', $this->payload())->assertCreated()->json('data.id');

        $this->assertSame($assets['ad1']->id, AdCampaign::find($id)->social_account_id);
        $this->assertStringContainsString('/act_FIRST-', $this->posts('/campaigns')[0]->url());
    }

    public function test_another_clients_ad_account_or_page_cannot_be_chosen(): void
    {
        [$account] = $this->tenant();
        [, $otherAssets] = $this->tenant();
        $user = $this->user($account);

        $this->actingAs($user)->postJson('/api/social/ads/launch', $this->payload(['ad_account_id' => $otherAssets['ad1']->id]))
            ->assertStatus(422)->assertJsonPath('message', 'The chosen ad account is not connected to this client any more. Choose another one.');
        $this->postJson('/api/social/ads/launch', $this->payload(['facebook_page_id' => $otherAssets['page1']->id]))
            ->assertStatus(422)->assertJsonPath('message', 'The chosen Facebook Page is not connected to this client any more. Choose another one.');
        $this->getJson('/api/social/ads/account?ad_account_id='.$otherAssets['ad1']->id)->assertStatus(422);

        $this->assertSame(0, AdCampaign::count());
        $this->assertSame([], $this->posts('/campaigns'));
    }

    public function test_account_info_and_lead_forms_follow_the_choice(): void
    {
        [$account, $assets] = $this->tenant();
        $this->actingAs($this->user($account));

        $this->getJson('/api/social/ads/account?ad_account_id='.$assets['ad2']->id)->assertOk();
        $this->getJson('/api/social/ads/lead-forms?facebook_page_id='.$assets['page2']->id)->assertOk()->assertJsonCount(1, 'data');

        $urls = collect(Http::recorded())->map(fn ($pair) => (string) parse_url($pair[0]->url(), PHP_URL_PATH))->all();
        $this->assertTrue(collect($urls)->contains(fn ($u) => str_contains($u, '/act_SECOND-')), 'account info read from the chosen ad account');
        $this->assertTrue(collect($urls)->contains(fn ($u) => str_contains($u, '/PAGE-PR-') && str_ends_with($u, '/leadgen_forms')), 'forms of the chosen Page');
    }
}
