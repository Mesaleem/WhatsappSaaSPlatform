<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AdAttribution;
use App\Models\AdCampaign;
use App\Models\Capability;
use App\Models\CommentAutomationEvent;
use App\Models\CommentAutomationRule;
use App\Models\CrmLead;
use App\Models\SocialAccount;
use App\Models\SocialProviderConfig;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WhatsAppSession;
use App\Services\Comments\CommentAutomationService;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 2026-12-05 red-team of the Social and Ads modules (owner request). Each test is one attack that worked (or
 * crashed the server) before the fixes of the same day; see PROJECT_STATE.md §5 "Social + Ads red-team".
 * The broad sweeps (no login, permission, capability, module, agent scope, junk-input fuzz) live in
 * CriticalRouteAuthorizationSweepTest and RedTeamRouteFuzzTest and still pass.
 *
 * @group redteam
 */
class SocialAdsRedTeamTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_SECRET = 'platform-app-secret';

    /** @var array<string, array{0: int, 1: array<string, mixed>}> Graph answers by "METHOD path-regex" */
    private array $graph = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        SocialProviderConfig::create(['provider' => 'meta', 'client_id' => 'app', 'client_secret' => self::PLATFORM_SECRET, 'is_active' => true]);

        Http::fake(function (HttpRequest $request) {
            $key = $request->method().' '.parse_url($request->url(), PHP_URL_PATH);
            foreach ($this->graph as $pattern => [$status, $body]) {
                if (preg_match($pattern, $key)) {
                    return Http::response($body, $status);
                }
            }

            return Http::response(['success' => true, 'id' => 'X-'.uniqid(), 'data' => []]);
        });
    }

    // ================================================================ fixtures

    private function tenant(array $capabilities = ['ads', 'social', 'crm']): Account
    {
        $account = Account::factory()->create(['allow_facebook' => true, 'allow_instagram' => true]);
        Subscription::factory()->create(['account_id' => $account->id]);
        foreach ($capabilities as $slug) {
            AccountEntitlement::firstOrCreate(['account_id' => $account->id, 'capability_id' => Capability::where('slug', $slug)->value('id')], ['source' => 'manual_grant']);
        }

        return $account->fresh();
    }

    private function asset(Account $account, string $type, ?string $providerId = null): SocialAccount
    {
        return SocialAccount::create([
            'account_id' => $account->id, 'provider' => 'meta', 'asset_type' => $type,
            'provider_id' => $providerId ?? $type.'-'.$account->id, 'name' => $type,
            'access_token' => 'EAA-'.$account->id, 'health_status' => SocialAccount::HEALTH_CONNECTED,
        ]);
    }

    private function user(Account $account, string $role = 'admin'): User
    {
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function campaign(Account $account, array $attributes = []): AdCampaign
    {
        $ad = SocialAccount::forAccount($account->id)->where('asset_type', 'meta_ad_account')->first() ?? $this->asset($account, 'meta_ad_account', 'act_'.$account->id);

        return AdCampaign::create($attributes + [
            'account_id' => $account->id, 'social_account_id' => $ad->id,
            'meta_campaign_id' => 'CMP-'.uniqid(), 'meta_adset_id' => 'SET-'.uniqid(), 'meta_ad_id' => 'AD-'.uniqid(),
            'name' => 'RT', 'objective' => 'LEAD_GENERATION', 'status' => AdCampaign::STATUS_ACTIVE, 'daily_budget' => 500, 'currency' => 'INR',
        ]);
    }

    /** @return list<string> "METHOD path" of every outbound call */
    private function calls(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0]->method().' '.$pair[0]->url())->values()->all();
    }

    // ================================================================ 1. webhook signed with a tenant's own app secret

    public function test_a_tenant_app_secret_cannot_sign_entries_for_another_tenants_number(): void
    {
        $attacker = $this->tenant();
        WhatsAppSession::create(['account_id' => $attacker->id, 'status' => 'connected', 'meta_phone_number_id' => '1110001',
            'meta_waba_id' => 'WABA-A', 'meta_access_token' => 'EAAG', 'meta_app_secret' => 'attacker-own-secret', 'meta_webhook_verify_token' => 'V1']);
        $victim = $this->tenant();
        WhatsAppSession::create(['account_id' => $victim->id, 'status' => 'connected', 'meta_phone_number_id' => '2220002',
            'meta_waba_id' => 'WABA-B', 'meta_access_token' => 'EAAG', 'meta_webhook_verify_token' => 'V2']);
        $this->campaign($victim, ['meta_ad_id' => 'VICTIM-AD']);

        $post = function (string $wamid, string $secret) {
            $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [
                ['id' => 'WABA-A', 'changes' => []],   // names the attacker's WABA so its secret is a candidate
                ['id' => 'WABA-B', 'changes' => [['field' => 'messages', 'value' => [
                    'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '2220002'],
                    'contacts' => [['profile' => ['name' => 'Fake'], 'wa_id' => '919800000001']],
                    'messages' => [['from' => '919800000001', 'id' => $wamid, 'timestamp' => '1700000000', 'type' => 'text', 'text' => ['body' => 'hi'],
                        'referral' => ['source_id' => 'VICTIM-AD', 'source_type' => 'ad', 'ctwa_clid' => 'C-'.$wamid]]],
                ]]]],
            ]]);

            return $this->call('POST', '/api/webhooks/meta', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
            ], $body);
        };

        $post('wamid.FORGED', 'attacker-own-secret')->assertOk();
        $this->assertSame(0, AdAttribution::where('account_id', $victim->id)->count(), 'forged referral reached the victim');

        // Control: the same delivery signed by Meta's platform app is processed.
        $post('wamid.REAL', self::PLATFORM_SECRET)->assertOk();
        $this->assertSame(1, AdAttribution::where('account_id', $victim->id)->count());
    }

    // ================================================================ 2. budgets past the column size

    public function test_oversized_budgets_are_refused_without_sql_in_the_answer_or_a_meta_call(): void
    {
        $account = $this->tenant();
        $this->asset($account, 'facebook_page');
        $user = $this->user($account);
        $campaign = $this->campaign($account);

        $launch = $this->actingAs($user)->postJson('/api/social/ads/launch', [
            'campaign_name' => 'x', 'objective' => 'LEAD_GENERATION', 'daily_budget' => 1e12, 'cpl_threshold' => 1e12,
            'targeting_specs' => ['countries' => ['IN'], 'age_min' => 18, 'age_max' => 45],
            'creative' => ['headline' => 'h', 'primary_text' => 'p', 'link_url' => 'https://property.example.test/sai-crest', 'lead_gen_form_id' => '123'],
        ]);
        $launch->assertStatus(422);
        $this->assertStringNotContainsStringIgnoringCase('insert into', (string) $launch->getContent());
        $this->assertStringNotContainsStringIgnoringCase('SQLSTATE', (string) $launch->getContent());

        $this->actingAs($user)->patchJson("/api/social/ads/{$campaign->id}/cpl-threshold", ['cpl_threshold' => 1e12])->assertStatus(422);

        Http::fake(fn () => Http::response(['success' => true]));
        $this->actingAs($user)->patchJson("/api/social/ads/{$campaign->id}/budget", ['budget' => 5e8])->assertStatus(422);
        $this->assertSame([], $this->calls(), 'Meta must not be changed for a budget we cannot store');
    }

    // ================================================================ 3. targeting lists drive one Graph call per item

    public function test_targeting_lists_are_bounded(): void
    {
        $account = $this->tenant();
        $this->asset($account, 'meta_ad_account', 'act_'.$account->id);
        $user = $this->user($account);

        $this->actingAs($user)->postJson('/api/social/ads/reach-estimate', ['targeting_specs' => [
            'countries' => ['IN'], 'age_min' => 18, 'age_max' => 65, 'interests' => array_map(fn ($i) => "interest {$i}", range(1, 500)),
        ]])->assertStatus(422)->assertJsonValidationErrors('targeting_specs.interests');

        $this->actingAs($user)->postJson('/api/social/ads/reach-estimate', ['targeting_specs' => [
            'countries' => array_fill(0, 500, 'IN'), 'age_min' => 18, 'age_max' => 65,
        ]])->assertStatus(422)->assertJsonValidationErrors('targeting_specs.countries');

        $this->assertSame([], array_filter($this->calls(), fn ($c) => str_contains($c, '/search')), 'no Graph search for a refused request');
    }

    public function test_meta_search_endpoints_are_rate_limited(): void
    {
        foreach (['api/social/ads/locations', 'api/social/ads/targeting-search', 'api/social/ads/reach-estimate'] as $uri) {
            $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === $uri);
            $this->assertNotNull($route, $uri);
            $this->assertNotEmpty(array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')), "{$uri} has no throttle");
        }
    }

    // ================================================================ 4. non-numeric ids

    public function test_non_numeric_ids_are_404_not_server_errors(): void
    {
        $account = $this->tenant();
        $user = $this->user($account);

        foreach ([
            ['POST', '/api/social/ads/abc/pause'], ['POST', '/api/social/ads/abc/resume'], ['PATCH', '/api/social/ads/abc/cpl-threshold'],
            ['PUT', '/api/social/comment-rules/abc'], ['DELETE', '/api/social/comment-rules/abc'], ['GET', '/api/social/leads/abc'],
            ['GET', '/api/social/organic-posts/abc'], ['DELETE', '/api/social/organic-posts/abc'], ['POST', '/api/social/organic-posts/abc/retry'],
            ['GET', '/api/social/organic-posts/abc/insights'], ['DELETE', '/api/social/accounts/abc'], ['POST', '/api/social/accounts/abc/check'],
            ['PATCH', '/api/social/ads/abc/budget'],
        ] as [$method, $uri]) {
            $status = $this->actingAs($user)->json($method, $uri, ['cpl_threshold' => 1, 'keyword' => 'k'])->getStatusCode();
            $this->assertSame(404, $status, "{$method} {$uri}");
        }
    }

    // ================================================================ 5. negative page size

    public function test_the_leads_page_size_cannot_be_made_unbounded(): void
    {
        $account = $this->tenant();
        $user = $this->user($account);
        foreach (range(1, 120) as $i) {
            \App\Models\Lead::create(['account_id' => $account->id, 'provider' => 'meta', 'provider_lead_id' => "L{$i}", 'lead_name' => "L{$i}"]);
        }

        foreach (['-1', '0', '100000'] as $size) {
            $rows = $this->actingAs($user)->getJson("/api/social/leads?per_page={$size}")->assertOk()->json('data');
            $this->assertLessThanOrEqual(100, count($rows), "per_page={$size}");
        }
    }

    // ================================================================ 6–8. media upload

    public function test_media_upload_needs_social_or_ads_and_is_rate_limited(): void
    {
        Storage::fake('public');
        $none = $this->tenant(['crm']);
        $this->actingAs($this->user($none))->post('/api/social/media/upload', ['media' => UploadedFile::fake()->image('a.jpg', 10, 10)], ['Accept' => 'application/json'])
            ->assertForbidden();
        $this->assertSame([], Storage::disk('public')->allFiles());

        $ads = $this->tenant(['ads']);
        $this->actingAs($this->user($ads))->post('/api/social/media/upload', ['media' => UploadedFile::fake()->image('a.jpg', 10, 10)], ['Accept' => 'application/json'])
            ->assertCreated();

        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/social/media/upload');
        $this->assertNotEmpty(array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')));
    }

    public function test_the_stored_extension_comes_from_the_file_content_not_its_name(): void
    {
        Storage::fake('public');
        $user = $this->user($this->tenant());
        $gif = UploadedFile::fake()->createWithContent('page.html', "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;<script>alert(1)</script>");

        // Already defended before 2026-12-05: the `mimes` rule also checks the name, so this is refused (422).
        $this->actingAs($user)->post('/api/social/media/upload', ['media' => $gif], ['Accept' => 'application/json'])->assertStatus(422);

        // A name that differs from the content but is itself allowed: stored under an image extension. (A fake
        // upload reports its type from the name, so whether it lands as .gif or as a converted .jpg here depends
        // on the test double; with a real upload the extension comes from finfo — the bytes.)
        $path = $this->actingAs($user)->post('/api/social/media/upload', ['media' => UploadedFile::fake()->createWithContent('photo.png', (string) $gif->get())], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.path');
        $this->assertMatchesRegularExpression('/\.(gif|jpg)$/', $path);
    }

    public function test_a_png_declaring_huge_dimensions_is_not_decoded(): void
    {
        if (! function_exists('imagepng')) {
            $this->markTestSkipped('GD is not installed.');
        }
        Storage::fake('public');
        $user = $this->user($this->tenant());

        // A real 1×1 PNG whose header claims 30000×30000 (a decompression bomb for GD).
        $img = imagecreatetruecolor(1, 1);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        $ihdr = substr($png, 12, 4).pack('NN', 30000, 30000).substr($png, 24, 5);
        $png = substr($png, 0, 12).$ihdr.pack('N', crc32($ihdr)).substr($png, 33);

        $res = $this->actingAs($user)->post('/api/social/media/upload', ['media' => UploadedFile::fake()->createWithContent('bomb.png', $png)], ['Accept' => 'application/json']);

        $this->assertLessThan(500, $res->getStatusCode());
    }

    // ================================================================ 9–10. crashes

    public function test_a_story_without_a_caption_is_not_a_server_error(): void
    {
        $account = $this->tenant();
        $this->asset($account, 'facebook_page');
        $status = $this->actingAs($this->user($account))->postJson('/api/social/organic-posts', [
            'platform' => 'facebook', 'post_format' => 'story', 'media_url' => 'https://cdn.example.com/s.jpg', 'media_type' => 'image',
        ])->getStatusCode();

        $this->assertLessThan(500, $status);
    }

    public function test_junk_to_a_non_meta_social_webhook_is_not_a_server_error(): void
    {
        $this->postJson('/api/social/webhook/linkedin', ['entry' => 'x'])->assertOk();
        $this->postJson('/api/social/webhook/google', ['entry' => ['a' => 1]])->assertOk();
    }

    // ================================================================ 11. inbox thread id → Graph path

    public function test_an_inbox_thread_id_cannot_steer_the_graph_path(): void
    {
        $account = $this->tenant();
        $page = $this->asset($account, 'facebook_page');
        $user = $this->user($account);

        foreach (["facebook:{$page->id}:me/accounts?x=", "facebook:{$page->id}:../{$page->provider_id}", "facebook:{$page->id}:t_1&access_token=x"] as $thread) {
            $this->actingAs($user)->postJson('/api/social/inbox/send', ['thread_id' => $thread, 'message' => 'hi'])->assertStatus(422);
        }
        $this->assertSame([], $this->calls());
    }

    // ================================================================ 12. CRM visibility on the conversion value

    public function test_a_salesperson_cannot_read_or_write_a_colleagues_lead_value(): void
    {
        $account = $this->tenant();
        $owner = $this->user($account, 'sales');
        $other = $this->user($account, 'sales');
        foreach ([$owner, $other] as $u) {
            $u->givePermissionTo('social_ads.view');
        }
        $lead = CrmLead::factory()->create(['account_id' => $account->id, 'assigned_user_id' => $owner->id]);

        $this->actingAs($other)->getJson("/api/crm/leads/{$lead->id}/conversion-value")->assertNotFound();
        $this->actingAs($other)->patchJson("/api/crm/leads/{$lead->id}/conversion-value", ['value' => 999999, 'currency' => 'INR'])->assertNotFound();
        $this->assertNotSame(404, $this->actingAs($owner)->getJson("/api/crm/leads/{$lead->id}/conversion-value")->getStatusCode(), 'control: the assignee reaches it');
    }

    // ================================================================ 13. comment auto-reply loop

    public function test_the_page_never_auto_replies_to_its_own_comment(): void
    {
        $account = $this->tenant();
        $page = $this->asset($account, 'facebook_page', 'PAGE-777');
        CommentAutomationRule::create(['account_id' => $account->id, 'keyword' => 'price',
            'public_reply_template' => 'Our price is in your DMs', 'private_dm_template' => 'Here is the price', 'is_active' => true]);

        app(CommentAutomationService::class)->handle(['id' => 'PAGE-777', 'changes' => [['field' => 'feed', 'value' => [
            'item' => 'comment', 'verb' => 'add', 'comment_id' => 'self-1', 'post_id' => 'p-1', 'message' => 'Our price is in your DMs', 'from' => ['id' => 'PAGE-777'],
        ]]]]);

        $this->assertSame(0, CommentAutomationEvent::count());
        $this->assertSame([], $this->calls());

        // Control: a customer's comment is answered.
        app(CommentAutomationService::class)->handle(['id' => 'PAGE-777', 'changes' => [['field' => 'feed', 'value' => [
            'item' => 'comment', 'verb' => 'add', 'comment_id' => 'cust-1', 'post_id' => 'p-1', 'message' => 'price?', 'from' => ['id' => 'USER-1'],
        ]]]]);
        $this->assertSame(1, CommentAutomationEvent::count());
        $this->assertNotNull($page->id);
    }

    // ================================================================ 14–15. Auto-Budget Guard gaps

    public function test_a_total_budget_campaign_is_paused_for_zero_conversions_too(): void
    {
        $account = $this->tenant();
        $campaign = $this->campaign($account, [
            'budget_type' => AdCampaign::BUDGET_LIFETIME, 'daily_budget' => 0, 'lifetime_budget' => 3000,
            'start_time' => now()->subDay(), 'end_time' => now()->addDays(2),
        ]);
        // 3 days → ₹1,000 a day; ₹950 spent today with no leads.
        $this->graph['#/insights$#'] = [200, ['data' => [['spend' => '950', 'impressions' => '4000', 'actions' => []]]]];

        $this->artisan('ads:check-performance-rules')->assertSuccessful();

        $this->assertSame(AdCampaign::STATUS_PAUSED, $campaign->fresh()->status);
    }

    public function test_a_campaign_resumed_in_ads_manager_is_watched_again(): void
    {
        $account = $this->tenant();
        $campaign = $this->campaign($account, ['status' => AdCampaign::STATUS_PAUSED, 'meta_stop_status' => 'CAMPAIGN_PAUSED']);
        $this->graph['#^GET /v\d+\.\d+/'.preg_quote($campaign->meta_campaign_id, '#').'$#'] = [200, ['effective_status' => 'ACTIVE']];
        $this->graph['#/insights$#'] = [200, ['data' => [['spend' => '10', 'impressions' => '100', 'actions' => []]]]];

        $this->artisan('ads:check-performance-rules')->assertSuccessful();

        $fresh = $campaign->fresh();
        $this->assertSame(AdCampaign::STATUS_ACTIVE, $fresh->status);
        $this->assertNull($fresh->meta_stop_status);
        $this->assertNotNull($fresh->last_checked_at);

        // A campaign we paused ourselves (no Meta stop status) is left alone.
        $ours = $this->campaign($account, ['status' => AdCampaign::STATUS_PAUSED]);
        $this->artisan('ads:check-performance-rules')->assertSuccessful();
        $this->assertSame(AdCampaign::STATUS_PAUSED, $ours->fresh()->status);
    }
}
