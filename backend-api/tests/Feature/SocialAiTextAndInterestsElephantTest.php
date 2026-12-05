<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AiOperation;
use App\Models\Capability;
use App\Models\PlatformSetting;
use App\Models\SocialAccount;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Ai\Billing\AiDailyAllowance;
use App\Services\Credits\CreditService;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * @group elephant
 *
 * Load (2026-12-05) for ad text on the free daily AI credits and for typed interests:
 *  - many generations on one client: every request stays small and the books balance (free used ≤ allowance,
 *    free + wallet = what the operations charged, the wallet never below zero);
 *  - many clients at once: each has its own free allowance;
 *  - the largest allowed targeting (25 typed interests, 3 × 50 picked items, 50 locations): bounded Graph calls,
 *    bounded queries, no slowdown.
 */
class SocialAiTextAndInterestsElephantTest extends TestCase
{
    use RefreshDatabase;

    private const SECONDS = 3.0;

    private const QUERIES = 60;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        config([
            'ai.default' => 'openai', 'ai.enabled' => ['openai'], 'ai.retries' => 0,
            'ai.providers.openai.api_key' => 'sk-test', 'ai.providers.openai.model' => 'gpt-test',
            'ai.providers.openai.base_url' => 'https://api.openai.com/v1',
            'ai.credits.tokens_per_credit' => 1000, 'ai.credits.minimum_per_operation' => 1, 'ai.credits.missing_usage' => 'minimum',
        ]);
        $variants = array_map(fn ($i) => ['hook' => "Hook {$i}", 'caption' => "Caption {$i}", 'cta' => "CTA {$i}"], range(1, 5));

        Http::fake(function (HttpRequest $request) use ($variants) {
            $url = $request->url();
            if (str_contains($url, 'api.openai.com')) {
                return Http::response(['model' => 'gpt-test', 'choices' => [['message' => ['content' => json_encode(['variants' => $variants])], 'finish_reason' => 'stop']],
                    'usage' => ['prompt_tokens' => 700, 'completion_tokens' => 600]]);
            }
            $path = (string) parse_url($url, PHP_URL_PATH);
            if (str_ends_with($path, '/search')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $q = (string) ($query['q'] ?? '');

                // "match N" words are Meta interests; anything else (1BHK…) is not.
                return Http::response(['data' => str_starts_with($q, 'match ') ? [['id' => (string) (6000000 + (int) substr($q, 6)), 'name' => $q]] : []]);
            }
            if (str_ends_with($path, '/reachestimate')) {
                return Http::response(['data' => ['users_lower_bound' => 900000, 'users_upper_bound' => 1100000]]);
            }
            if (str_ends_with($path, '/delivery_estimate')) {
                return Http::response(['data' => [['daily_outcomes_curve' => [['spend' => 0, 'reach' => 0, 'actions' => 0], ['spend' => 100000, 'reach' => 9000, 'actions' => 30]]]]]);
            }
            $n = ++$this->seq;

            return match (true) {
                str_ends_with($path, '/campaigns') => Http::response(['id' => "CMP-{$n}"]),
                str_ends_with($path, '/adsets') => Http::response(['id' => "SET-{$n}"]),
                str_ends_with($path, '/adcreatives') => Http::response(['id' => "CR-{$n}"]),
                str_ends_with($path, '/ads') => Http::response(['id' => "AD-{$n}"]),
                preg_match('#/act_\d+$#', $path) === 1 => Http::response(['currency' => 'INR', 'account_status' => 1]),
                default => Http::response(['success' => true]),
            };
        });
    }

    private function adsTenant(int $wallet = 0): Account
    {
        $account = Account::factory()->create(['allow_facebook' => true, 'allow_instagram' => true]);
        Subscription::factory()->create(['account_id' => $account->id]);
        foreach (['ads', 'crm', 'social'] as $slug) {
            AccountEntitlement::firstOrCreate(['account_id' => $account->id, 'capability_id' => Capability::where('slug', $slug)->value('id')], ['source' => 'manual_grant']);
        }
        foreach (['meta_ad_account' => 'act_'.$account->id.'00', 'facebook_page' => 'page-'.$account->id] as $type => $id) {
            SocialAccount::create(['account_id' => $account->id, 'provider' => 'meta', 'asset_type' => $type, 'provider_id' => $id, 'name' => $type,
                'access_token' => 'EAA-token', 'health_status' => SocialAccount::HEALTH_CONNECTED]);
        }
        if ($wallet > 0) {
            app(CreditService::class)->grant($account, $wallet, 'test:grant:'.uniqid());
        }

        return $account->fresh();
    }

    private function user(Account $account, string $role = 'admin'): User
    {
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /** @return array{0: \Illuminate\Testing\TestResponse, 1: int, 2: float, 3: int} response, queries, seconds, Graph calls */
    private function measure(callable $call): array
    {
        $before = count(Http::recorded());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $t = microtime(true);
        $res = $call();
        $secs = microtime(true) - $t;
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$res, $queries, $secs, count(Http::recorded()) - $before];
    }

    private function generate(User $user)
    {
        return $this->actingAs($user)->withHeaders(['Idempotency-Key' => 'el-'.uniqid('', true)])->postJson('/api/social/ai/generate', [
            'business_name' => 'Skyline Homes', 'target_industry' => 'Real estate', 'offer_details' => '1BHK and 2BHK in Thane',
            'target_goal' => 'PAID_LEAD_AD', 'tone' => 'High-Converting',
        ]);
    }

    public function test_sixty_generations_on_one_client_stay_small_and_the_books_balance(): void
    {
        PlatformSetting::put(PlatformSetting::AI_FREE_DAILY_CLIENT, '30');
        $account = $this->adsTenant(wallet: 200);
        $user = $this->user($account);
        $walletBefore = (int) app(CreditService::class)->balance($account)['available'];

        $maxQueries = 0;
        $maxSecs = 0.0;
        $ok = 0;
        for ($i = 0; $i < 60; $i++) {
            [$res, $queries, $secs] = $this->measure(fn () => $this->generate($user));
            $ok += $res->isOk() ? 1 : 0;
            $maxQueries = max($maxQueries, $queries);
            $maxSecs = max($maxSecs, $secs);
        }

        $this->assertSame(60, $ok, 'free credits first, then the wallet: all 60 are paid for');
        $this->assertLessThanOrEqual(self::QUERIES, $maxQueries, "a generation ran {$maxQueries} queries");
        $this->assertLessThan(self::SECONDS, $maxSecs);

        $free = app(AiDailyAllowance::class)->summary($account);
        $walletSpent = $walletBefore - (int) app(CreditService::class)->balance($account)['available'];
        $charged = (int) AiOperation::where('account_id', $account->id)->sum('credits_charged');

        $this->assertLessThanOrEqual(30, $free['used'], 'never more than the free allowance');
        // A call holds its estimate from the free credits only when the whole estimate fits; a remainder smaller than
        // one call's estimate is left for tomorrow and the wallet pays (by design, AiDailyAllowance::hold).
        $this->assertGreaterThanOrEqual(30 - 3, $free['used'], 'the free allowance is used before the wallet');
        $this->assertGreaterThan(0, $walletSpent, 'then the wallet pays');
        $this->assertSame($charged, $free['used'] + $walletSpent, 'free + wallet = what the operations charged');
        $this->assertGreaterThanOrEqual(0, (int) app(CreditService::class)->balance($account)['available']);
    }

    public function test_forty_clients_each_keep_their_own_free_allowance(): void
    {
        PlatformSetting::put(PlatformSetting::AI_FREE_DAILY_CLIENT, '10');
        $accounts = [];
        for ($i = 0; $i < 40; $i++) {
            $account = $this->adsTenant();
            $this->generate($this->user($account))->assertOk();
            $accounts[] = $account;
        }

        $used = array_map(fn (Account $a) => app(AiDailyAllowance::class)->summary($a)['used'], $accounts);
        $this->assertCount(1, array_unique($used), 'every client paid the same, from its own allowance');
        $this->assertGreaterThan(0, $used[0]);
        $this->assertLessThanOrEqual(10, $used[0]);
        $this->assertSame(40, AiOperation::distinct('account_id')->count('account_id'));
    }

    public function test_the_largest_typed_interest_list_is_bounded_whether_it_matches_or_not(): void
    {
        $user = $this->user($this->adsTenant(), 'social_marketer');
        $launch = fn (array $words) => $this->actingAs($user)->postJson('/api/social/ads/launch', [
            'campaign_name' => 'Big', 'objective' => 'TRAFFIC', 'daily_budget' => 500,
            'targeting_specs' => ['countries' => ['IN'], 'age_min' => 25, 'age_max' => 55, 'interests' => $words],
            'creative' => ['image_url' => 'https://cdn.example.test/a.jpg', 'headline' => 'h', 'primary_text' => 'p', 'link_url' => 'https://homes.example.test'],
        ]);

        // 25 words, none a Meta interest: refused after at most 25 searches, nothing written to Meta.
        [$res, $queries, $secs, $graph] = $this->measure(fn () => $launch(array_map(fn ($i) => "{$i}BHK", range(1, 25))));
        $res->assertStatus(422);
        $this->assertLessThanOrEqual(25 + 3, $graph, "{$graph} Graph calls for a refused launch");
        $this->assertLessThan(self::SECONDS, $secs);
        $this->assertLessThanOrEqual(self::QUERIES, $queries);

        // 25 words, all Meta interests: the check stops at the first match, the ad set resolves all 25.
        [$res, $queries, $secs, $graph] = $this->measure(fn () => $launch(array_map(fn ($i) => "match {$i}", range(1, 25))));
        $res->assertCreated();
        $searches = collect(Http::recorded())->filter(fn ($p) => str_ends_with((string) parse_url($p[0]->url(), PHP_URL_PATH), '/search'))->count();
        $this->assertLessThanOrEqual(25 + 25 + 1, $searches);
        $this->assertLessThanOrEqual(40, $graph, "{$graph} Graph calls for one launch");
        $this->assertLessThan(self::SECONDS, $secs);
        $this->assertLessThanOrEqual(self::QUERIES, $queries);
    }

    public function test_the_estimate_with_the_largest_targeting_is_bounded(): void
    {
        $user = $this->user($this->adsTenant(), 'social_marketer');
        $items = fn (int $base) => array_map(fn ($i) => ['id' => (string) ($base + $i), 'name' => "item {$i}"], range(1, 50));

        [$res, $queries, $secs, $graph] = $this->measure(fn () => $this->actingAs($user)->postJson('/api/social/ads/reach-estimate', [
            'targeting_specs' => [
                'countries' => ['IN'], 'age_min' => 18, 'age_max' => 65,
                'locations' => array_map(fn ($i) => ['key' => (string) (1000 + $i), 'type' => 'city', 'name' => "City {$i}", 'radius_km' => 25], range(1, 50)),
                'detailed' => ['interests' => $items(6000000), 'work_positions' => $items(7000000), 'work_employers' => $items(8000000)],
            ],
            'objective' => 'LEAD_GENERATION', 'daily_budget' => 100,
        ]));

        $res->assertOk()->assertJsonPath('data.daily.daily_budget', 100);
        $this->assertLessThanOrEqual(6, $graph, "{$graph} Graph calls for one estimate");
        $this->assertLessThan(self::SECONDS, $secs);
        $this->assertLessThanOrEqual(self::QUERIES, $queries);
    }
}
