<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 2026-12-05 "elephant" load test for the Social and Ads modules (owner request). One Ads + CRM client is
 * filled with a large account's worth of data, then every Social / Ads list, dashboard and report endpoint
 * must answer within a time budget, with a bounded number of queries and a bounded response size — a list
 * that returns every row, or a query per row, fails here.
 *
 * ELEPHANT_TRACE=1 prints one line per endpoint (seconds, queries, KB).
 *
 * @group elephant
 */
class SocialAdsElephantTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = 50;

    private const CAMPAIGNS = 3000;

    private const METRIC_DAYS = 30;

    private const ATTRIBUTIONS = 20000;

    private const LEADS = 20000;

    private const POSTS = 10000;

    private const RULES = 2000;

    /** Response-size ceiling: a list endpoint that serialises everything blows through it. */
    private const MAX_KB = 1024;

    private const MAX_QUERIES = 40;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        Http::fake(fn () => Http::response(['data' => []], 200));
        Mail::fake();
        Queue::fake();
        Bus::fake();

        $super = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $super->assignRole('super_admin');
        $id = $this->actingAs($super)->postJson('/api/admin/accounts', [
            'company_name' => 'Elephant Ads', 'admin_name' => 'Owner', 'admin_email' => 'ads-'.Str::random(8).'@load.test',
            'admin_password' => 'secret-pass', 'primary_phone' => '9800000000', 'admin_phone' => '9800000001',
            'module_assignment' => 'both', 'plan_key' => 'meta_ads_crm', 'payment_method' => 'cash',
        ])->assertCreated()->json('id');
        $this->owner = User::where('account_id', $id)->orderBy('id')->firstOrFail();
        $this->app['auth']->forgetGuards();

        $this->seedVolume((int) $id);
    }

    private function seedVolume(int $accountId): void
    {
        $now = now()->toDateTimeString();
        $this->bulk('social_accounts', fn ($i) => [
            'account_id' => $accountId, 'provider' => 'meta', 'asset_type' => $i % 2 ? 'facebook_page' : 'instagram',
            'provider_id' => 'P'.$i, 'name' => "Page {$i}", 'access_token' => null, 'health_status' => 'healthy',
            'created_at' => $now, 'updated_at' => $now,
        ], self::PAGES);
        $pageIds = DB::table('social_accounts')->where('account_id', $accountId)->pluck('id')->all();

        $this->bulk('ad_campaigns', fn ($i) => [
            'account_id' => $accountId, 'social_account_id' => $pageIds[$i % count($pageIds)],
            'meta_campaign_id' => 'C'.$i, 'meta_adset_id' => 'S'.$i, 'meta_ad_id' => 'A'.$i,
            'name' => "Campaign {$i} ".str_repeat('x', 40), 'objective' => 'OUTCOME_LEADS', 'status' => $i % 3 ? 'active' : 'paused',
            'daily_budget' => 500, 'last_spend' => $i, 'last_impressions' => $i * 10, 'last_leads' => $i % 7,
            'currency' => 'INR', 'budget_type' => 'daily', 'launch_spec' => json_encode(['targeting' => ['geo' => str_repeat('city,', 50)]]),
            'created_at' => $now, 'updated_at' => $now,
        ], self::CAMPAIGNS);
        $campaignIds = DB::table('ad_campaigns')->where('account_id', $accountId)->pluck('id')->all();

        $day = now()->startOfDay();
        $this->bulk('ad_campaign_daily_metrics', function ($i) use ($accountId, $campaignIds, $day, $now) {
            $c = intdiv($i - 1, self::METRIC_DAYS);

            return [
                'account_id' => $accountId, 'ad_campaign_id' => $campaignIds[$c],
                'metric_date' => $day->copy()->subDays(($i - 1) % self::METRIC_DAYS)->toDateString(),
                'spend' => 100, 'impressions' => 1000, 'leads' => 3, 'clicks' => 20, 'created_at' => $now, 'updated_at' => $now,
            ];
        }, self::CAMPAIGNS * self::METRIC_DAYS);

        $this->bulk('leads', fn ($i) => [
            'account_id' => $accountId, 'social_account_id' => $pageIds[$i % count($pageIds)], 'provider' => 'meta',
            'provider_lead_id' => 'L'.$i, 'form_id' => 'F'.($i % 20), 'ad_id' => 'A'.($i % self::CAMPAIGNS),
            'lead_name' => "Lead {$i}", 'lead_phone' => '98'.str_pad((string) $i, 8, '0', STR_PAD_LEFT), 'lead_email' => "l{$i}@x.test",
            'raw_field_data' => json_encode([['name' => 'city', 'values' => ['Pune']]]), 'created_at' => $now, 'updated_at' => $now,
        ], self::LEADS);

        $this->bulk('ad_attributions', fn ($i) => [
            'account_id' => $accountId, 'provider' => 'meta', 'channel' => 'whatsapp', 'source_type' => 'ad', 'source_id' => 'A'.($i % self::CAMPAIGNS),
            'referral_message_id' => 'wamid.'.$i, 'contact_phone' => '97'.str_pad((string) $i, 8, '0', STR_PAD_LEFT),
            'ad_campaign_id' => $campaignIds[$i % count($campaignIds)], 'referral_received_at' => $now,
            'converted_at' => $i % 5 ? null : $now, 'conversion_value' => $i % 5 ? null : 999, 'conversion_currency' => 'INR',
            'created_at' => $now, 'updated_at' => $now,
        ], self::ATTRIBUTIONS);

        $this->bulk('organic_posts', fn ($i) => [
            'account_id' => $accountId, 'social_account_id' => $pageIds[$i % count($pageIds)], 'provider' => 'meta',
            'platform' => $i % 2 ? 'facebook' : 'instagram', 'caption' => "Post {$i} ".str_repeat('y', 200),
            'media_url' => "https://cdn.example.com/{$i}.jpg", 'media_type' => 'image', 'status' => 'published',
            'external_post_id' => 'POST'.$i, 'published_at' => $now, 'origin' => 'manual', 'post_format' => 'post',
            'created_at' => $now, 'updated_at' => $now,
        ], self::POSTS);
        $postIds = DB::table('organic_posts')->where('account_id', $accountId)->pluck('id')->all();
        $this->bulk('organic_post_insights', fn ($i) => [
            'account_id' => $accountId, 'organic_post_id' => $postIds[$i - 1], 'provider' => 'meta', 'platform' => 'facebook',
            'provider_post_id' => 'POST'.$i, 'state' => 'fresh', 'impressions' => $i, 'reach' => $i, 'reactions' => 3, 'comments' => 1,
            'shares' => 1, 'metrics_fetched_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ], self::POSTS);

        $this->bulk('comment_automation_rules', fn ($i) => [
            'account_id' => $accountId, 'keyword' => "kw{$i}", 'public_reply_template' => str_repeat('Thanks! ', 20),
            'private_dm_template' => str_repeat('Hello there. ', 20), 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ], self::RULES);
    }

    private function bulk(string $table, \Closure $row, int $n): void
    {
        $buffer = [];
        for ($i = 1; $i <= $n; $i++) {
            $buffer[] = $row($i);
            if (count($buffer) === 500) {
                DB::table($table)->insert($buffer);
                $buffer = [];
            }
        }
        if ($buffer !== []) {
            DB::table($table)->insert($buffer);
        }
    }

    /** @return array{0: int, 1: int, 2: float, 3: int} status, queries, seconds, KB */
    private function hit(string $url): array
    {
        $this->app['auth']->forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $t = microtime(true);
        $res = $this->actingAs($this->owner)->getJson($url);
        $secs = microtime(true) - $t;
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $kb = (int) ceil(strlen((string) $res->getContent()) / 1024);
        if (getenv('ELEPHANT_TRACE')) {
            fwrite(STDERR, sprintf("%-55s %3d %6.2fs %5d q %6d KB\n", $url, $res->getStatusCode(), $secs, $queries, $kb));
        }

        return [$res->getStatusCode(), $queries, $secs, $kb];
    }

    /** @return list<string> */
    public static function endpoints(): array
    {
        return [
            '/api/social/accounts',
            '/api/social/ads',
            '/api/social/ads/attribution',
            '/api/social/ads/attribution?per_page=100',
            '/api/social/ads/attribution/summary',
            '/api/social/ads/dashboard',
            '/api/social/leads',
            '/api/social/leads?per_page=100',
            '/api/social/organic-posts',
            '/api/social/organic-posts/insights/summary',
            '/api/social/analytics/dashboard',
            '/api/social/analytics/top-posts',
            '/api/social/comment-rules',
            '/api/social/inbox/threads',
            '/api/social/reports/summary',
        ];
    }

    public function test_every_social_and_ads_list_stays_bounded_with_a_large_client(): void
    {
        $problems = [];
        foreach (self::endpoints() as $url) {
            [$status, $queries, $secs, $kb] = $this->hit($url);
            if ($status >= 500) {
                $problems[] = "{$url}: HTTP {$status}";

                continue;
            }
            if ($status !== 200) {
                continue; // not reachable on this plan (module / capability) — covered by the red-team suite
            }
            if ($secs > 3.0) {
                $problems[] = sprintf('%s: %.2fs (budget 3s)', $url, $secs);
            }
            if ($queries > self::MAX_QUERIES) {
                $problems[] = "{$url}: {$queries} queries (a query per row?)";
            }
            if ($kb > self::MAX_KB) {
                $problems[] = "{$url}: {$kb} KB response (returns every row?)";
            }
        }

        $this->assertSame([], $problems, "Elephant findings:\n".implode("\n", $problems));
    }

    public function test_paged_lists_cost_the_same_for_ten_rows_as_for_a_hundred(): void
    {
        foreach (['/api/social/leads', '/api/social/ads/attribution', '/api/social/ads', '/api/social/comment-rules', '/api/social/organic-posts'] as $url) {
            [, $q10] = $this->hit("{$url}?per_page=10");
            [$status, $q100] = $this->hit("{$url}?per_page=100");
            $this->assertSame(200, $status, $url);
            $this->assertLessThanOrEqual($q10 + 2, $q100, "{$url}: {$q10} queries for 10 rows but {$q100} for 100");
        }
    }
}
