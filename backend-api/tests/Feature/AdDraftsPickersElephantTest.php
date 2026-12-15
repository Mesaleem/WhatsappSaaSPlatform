<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AdCampaign;
use App\Models\AdCampaignDraft;
use App\Models\Capability;
use App\Models\SocialAccount;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 2026-12-13 "elephant" load test (owner request) for the day's Ads work: a client at the draft limit with
 * every draft at the size limit, hundreds of connected ad accounts / Pages / Instagram accounts, and other
 * clients holding thousands of drafts. Every new endpoint must stay inside a time, query and size budget.
 *
 * ELEPHANT_TRACE=1 prints one line per endpoint (seconds, queries, KB).
 *
 * @group elephant
 */
class AdDraftsPickersElephantTest extends TestCase
{
    use RefreshDatabase;

    private const OTHER_TENANTS = 40;

    private const DRAFTS_PER_OTHER_TENANT = 100;

    private const AD_ACCOUNTS = 200;

    private const PAGES = 200;

    private const INSTAGRAMS = 500;

    private const MAX_QUERIES = 25;

    private const MAX_SECONDS = 3.0;

    private Account $account;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);

        $n = 0;
        Http::fake(function (HttpRequest $request) use (&$n) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $n++;

            return match (true) {
                str_ends_with($path, '/campaigns') => Http::response(['id' => "CMP-{$n}"]),
                str_ends_with($path, '/adsets') => Http::response(['id' => "SET-{$n}"]),
                str_ends_with($path, '/adcreatives') => Http::response(['id' => "CR-{$n}"]),
                str_ends_with($path, '/ads') => Http::response(['id' => "AD-{$n}"]),
                (bool) preg_match('#/act_[\w-]+$#', $path) => Http::response(['account_status' => 1, 'currency' => 'INR', 'spend_cap' => '0', 'amount_spent' => '0']),
                default => Http::response(['data' => []]),
            };
        });

        $this->account = Account::factory()->create(['allow_facebook' => true, 'allow_instagram' => true]);
        Subscription::factory()->create(['account_id' => $this->account->id]);
        foreach (['ads', 'social'] as $slug) {
            AccountEntitlement::firstOrCreate(['account_id' => $this->account->id, 'capability_id' => Capability::where('slug', $slug)->value('id')], ['source' => 'manual_grant']);
        }
        $this->user = User::factory()->create(['account_id' => $this->account->id, 'is_active' => true]);
        $this->user->assignRole('social_marketer');

        $this->seedVolume();
    }

    /** A launch form at the stored size limit. */
    private static function bigForm(int $i): array
    {
        $form = ['campaign_name' => "Campaign {$i}", 'objective' => 'LEAD_GENERATION', 'locations' => [], 'primary_text' => ''];
        for ($l = 0; $l < 50; $l++) {
            $form['locations'][] = ['key' => (string) (1000000 + $l), 'type' => 'city', 'name' => "City {$l}, Maharashtra, India", 'radius_km' => 17];
        }
        $form['primary_text'] = str_repeat('x', AdCampaignDraft::MAX_FORM_BYTES - strlen(json_encode($form)) - 10);

        return $form;
    }

    private function seedVolume(): void
    {
        $now = now()->toDateTimeString();
        $id = $this->account->id;

        $rows = [];
        foreach (['meta_ad_account' => self::AD_ACCOUNTS, 'facebook_page' => self::PAGES, 'instagram' => self::INSTAGRAMS] as $type => $count) {
            for ($i = 0; $i < $count; $i++) {
                $rows[] = [
                    'account_id' => $id, 'provider' => 'meta', 'asset_type' => $type,
                    'provider_id' => ($type === 'meta_ad_account' ? 'act_' : strtoupper(substr($type, 0, 2)).'-').$i,
                    'name' => "{$type} {$i}", 'access_token' => null, 'health_status' => 'connected',
                    'metadata' => $type === 'instagram' ? json_encode(['linked_page_id' => 'FA-'.($i % self::PAGES)]) : null,
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('social_accounts')->insert($chunk);
        }
        // The first ad account and Page carry a token so a launch can run.
        SocialAccount::where('account_id', $id)->whereIn('asset_type', ['meta_ad_account', 'facebook_page'])->update(['access_token' => encrypt('EAA-token')]);

        $drafts = [];
        for ($i = 0; $i < AdCampaignDraft::MAX_PER_ACCOUNT; $i++) {
            $drafts[] = ['account_id' => $id, 'name' => "Draft {$i}", 'form' => json_encode(self::bigForm($i)), 'last_error' => str_repeat('e', 500), 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($drafts, 10) as $chunk) {
            DB::table('ad_campaign_drafts')->insert($chunk);
        }

        $small = json_encode(['campaign_name' => 'other']);
        for ($t = 0; $t < self::OTHER_TENANTS; $t++) {
            $other = Account::factory()->create()->id;
            $batch = [];
            for ($i = 0; $i < self::DRAFTS_PER_OTHER_TENANT; $i++) {
                $batch[] = ['account_id' => $other, 'name' => "Other {$i}", 'form' => $small, 'created_at' => $now, 'updated_at' => $now];
            }
            DB::table('ad_campaign_drafts')->insert($batch);
        }
    }

    /** Runs one request inside the budget and returns it. */
    private function measure(string $label, callable $request, int $maxKb): TestResponse
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $start = microtime(true);
        /** @var TestResponse $response */
        $response = $request();
        $seconds = microtime(true) - $start;
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $kb = strlen((string) $response->getContent()) / 1024;

        if (getenv('ELEPHANT_TRACE')) {
            fwrite(STDERR, sprintf("\n  %-34s %6.3fs %4d queries %8.1f KB", $label, $seconds, $queries, $kb));
        }
        $this->assertLessThan(500, $response->getStatusCode(), "{$label}: server error");
        $this->assertLessThanOrEqual(self::MAX_QUERIES, $queries, "{$label}: {$queries} queries");
        $this->assertLessThan(self::MAX_SECONDS, $seconds, "{$label}: {$seconds}s");
        $this->assertLessThanOrEqual($maxKb, $kb, "{$label}: {$kb} KB");

        return $response;
    }

    public function test_the_draft_list_stays_small_at_the_limit_and_shows_only_this_clients_drafts(): void
    {
        $this->actingAs($this->user);

        $list = $this->measure('GET drafts (50 x 64 KB)', fn () => $this->getJson('/api/social/ads/drafts'), 64);
        $list->assertOk()->assertJsonCount(AdCampaignDraft::MAX_PER_ACCOUNT, 'data')->assertJsonMissingPath('data.0.form');

        $id = $list->json('data.0.id');
        $this->measure('GET one draft (64 KB)', fn () => $this->getJson("/api/social/ads/drafts/{$id}"), 80)
            ->assertOk()->assertJsonCount(50, 'data.form.locations');
    }

    public function test_saving_at_the_limits_is_refused_quickly_and_a_full_size_save_is_fine(): void
    {
        $this->actingAs($this->user);

        $this->measure('POST draft over the count', fn () => $this->postJson('/api/social/ads/drafts', ['form' => ['a' => 1]]), 8)
            ->assertStatus(422)->assertJsonValidationErrors('name');

        $id = AdCampaignDraft::where('account_id', $this->account->id)->value('id');
        $this->measure('PUT full-size draft', fn () => $this->putJson("/api/social/ads/drafts/{$id}", ['name' => 'Full', 'form' => self::bigForm(99)]), 80)
            ->assertOk();
        $this->measure('PUT draft 1 byte over', fn () => $this->putJson("/api/social/ads/drafts/{$id}", ['form' => ['t' => str_repeat('x', AdCampaignDraft::MAX_FORM_BYTES)]]), 8)
            ->assertStatus(422);
    }

    public function test_the_assets_list_with_hundreds_of_connections_is_bounded(): void
    {
        $this->actingAs($this->user);

        $response = $this->measure('GET assets (200 + 200)', fn () => $this->getJson('/api/social/ads/assets'), 96);
        $response->assertOk()->assertJsonCount(self::AD_ACCOUNTS, 'data.ad_accounts')->assertJsonCount(self::PAGES, 'data.pages');
        $this->assertStringNotContainsString('EAA-token', $response->getContent());
    }

    public function test_a_launch_choosing_from_hundreds_of_connections_and_instagrams_stays_constant(): void
    {
        $this->actingAs($this->user);
        $adAccount = SocialAccount::where('account_id', $this->account->id)->where('asset_type', 'meta_ad_account')->orderByDesc('id')->value('id');
        $page = SocialAccount::where('account_id', $this->account->id)->where('asset_type', 'facebook_page')->orderByDesc('id')->value('id');
        $draft = AdCampaignDraft::where('account_id', $this->account->id)->value('id');

        $this->measure('POST launch (draft + pickers)', fn () => $this->postJson('/api/social/ads/launch', [
            'campaign_name' => 'Elephant', 'objective' => 'LEAD_GENERATION', 'daily_budget' => 99,
            'start_time' => now()->addHour()->setTimezone('Asia/Kolkata')->format('Y-m-d\TH:i:sP'),
            'targeting_specs' => ['countries' => ['IN'], 'age_min' => 25, 'age_max' => 50],
            'creative' => ['image_url' => null, 'headline' => 'Hi', 'primary_text' => 'Buy', 'link_url' => 'https://property.example.test/sai-crest', 'lead_gen_form_id' => '555'],
            'ad_account_id' => $adAccount, 'facebook_page_id' => $page, 'draft_id' => $draft,
        ]), 16)->assertCreated();

        $campaign = AdCampaign::sole();
        $this->assertSame($adAccount, $campaign->social_account_id);
        $this->assertNull(AdCampaignDraft::find($draft), 'the launched draft is gone');
    }
}
