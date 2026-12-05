<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AdCampaign;
use App\Models\AiOperation;
use App\Models\Capability;
use App\Models\PlatformSetting;
use App\Models\SocialAccount;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Ai\AiAuthorizer;
use App\Services\Ai\AiException;
use App\Services\Ai\Billing\AiDailyAllowance;
use App\Services\Credits\CreditService;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * @group redteam
 *
 * Red-team (2026-12-05) for two owner changes:
 *
 *  1. "AI ka 10 points hai aaj ka to ye issue kyun" — ad TEXT (headline / primary text / CTA) now runs on the free daily
 *     AI credits without the plan's `ai` capability. Attacks: overspending the free credits, spending another tenant's
 *     credits, skipping the module / permission / subscription gates, hostile input, and widening other AI features.
 *  2. "1BHK, 2BHK interest mein type hone chahiye" — Meta targets its own interests, not keywords. Attacks: typed words
 *     that are not Meta interests silently turning a narrow ad into everyone-in-the-city, raw text reaching Meta,
 *     unbounded estimate budgets.
 */
class SocialAiTextAndInterestsRedTeamTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/social/ai/generate';

    private const OPENAI = 'api.openai.com';

    /** Meta interest search answers by lower-cased query; anything else = no match. */
    private const INTERESTS = [
        'real estate' => ['id' => '6003397425735', 'name' => 'Real estate'],
        'apartment' => ['id' => '6003107902433', 'name' => 'Apartment'],
    ];

    private int $seq = 0;

    /** @var list<array<string, string>> the copy the fake AI answers with */
    private array $variants = [];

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
        $this->variants = array_map(fn ($i) => ['hook' => "Hook {$i}", 'caption' => "Caption {$i}", 'cta' => "CTA {$i}"], range(1, 5));

        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (str_contains($url, self::OPENAI)) {
                return Http::response(['model' => 'gpt-test', 'choices' => [['message' => ['content' => json_encode(['variants' => $this->variants])], 'finish_reason' => 'stop']],
                    'usage' => ['prompt_tokens' => 700, 'completion_tokens' => 600]]);
            }
            $path = (string) parse_url($url, PHP_URL_PATH);
            if (str_ends_with($path, '/search')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $hit = self::INTERESTS[strtolower(trim((string) ($query['q'] ?? '')))] ?? null;

                return Http::response(['data' => $hit ? [$hit] : []]);
            }
            $n = ++$this->seq;

            return match (true) {
                str_ends_with($path, '/campaigns') => Http::response(['id' => "CMP-{$n}"]),
                str_ends_with($path, '/adsets') => Http::response(['id' => "SET-{$n}"]),
                str_ends_with($path, '/adcreatives') => Http::response(['id' => "CR-{$n}"]),
                str_ends_with($path, '/ads') => Http::response(['id' => "AD-{$n}"]),
                default => Http::response(['success' => true]),
            };
        });
    }

    // ================================================================ fixtures

    /** The ₹1,499 Ads + CRM plan's shape: ads + crm + social, NO `ai`. */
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

    private function body(array $overrides = []): array
    {
        return $overrides + [
            'business_name' => 'Skyline Homes', 'target_industry' => 'Real estate',
            'offer_details' => '1BHK from ₹45 lakh, 2BHK from ₹65 lakh, Thane West', 'target_goal' => 'PAID_LEAD_AD', 'tone' => 'High-Converting',
        ];
    }

    private function generate(User $user, array $body = [], array $query = [])
    {
        return $this->actingAs($user)->withHeaders(['Idempotency-Key' => 'rt-'.uniqid()])
            ->postJson(self::URL.($query ? '?'.http_build_query($query) : ''), $this->body($body));
    }

    private function aiCalls(): int
    {
        return collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), self::OPENAI))->count();
    }

    private function wallet(Account $account): int
    {
        return (int) app(CreditService::class)->balance($account)['available'];
    }

    private function freeUsed(Account $account): int
    {
        return app(AiDailyAllowance::class)->summary($account)['used'];
    }

    private function launch(User $user, array $targeting)
    {
        return $this->actingAs($user)->postJson('/api/social/ads/launch', [
            'campaign_name' => 'Skyline', 'objective' => 'TRAFFIC', 'daily_budget' => 500,
            'targeting_specs' => $targeting + ['countries' => ['IN'], 'age_min' => 25, 'age_max' => 55],
            'creative' => ['image_url' => 'https://cdn.example.test/a.jpg', 'headline' => '2BHK in Thane', 'primary_text' => 'Visit us', 'link_url' => 'https://homes.example.test'],
        ]);
    }

    /** @return array<string, mixed>|null the targeting POSTed to /adsets */
    private function adsetTargeting(): ?array
    {
        $req = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->first(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/adsets'));
        if ($req === null) {
            return null;
        }
        $targeting = $req->data()['targeting'] ?? null;

        return is_string($targeting) ? json_decode($targeting, true) : $targeting;
    }

    // ================================================================ 1. AI ad text on the free daily credits

    public function test_the_ads_plan_writes_ad_text_from_todays_free_credits_with_an_empty_wallet(): void
    {
        PlatformSetting::put(PlatformSetting::AI_FREE_DAILY_CLIENT, '10');
        $account = $this->adsTenant(wallet: 0);

        $this->generate($this->user($account))->assertOk()->assertJsonCount(5, 'data.variants');

        $this->assertSame(1, $this->aiCalls());
        $this->assertGreaterThan(0, $this->freeUsed($account), 'paid from the free daily credits');
        $this->assertSame(0, $this->wallet($account), 'the wallet is never driven below zero');
    }

    public function test_with_no_free_credits_left_and_an_empty_wallet_nothing_is_generated(): void
    {
        PlatformSetting::put(PlatformSetting::AI_FREE_DAILY_CLIENT, '0');
        $account = $this->adsTenant(wallet: 0);

        $response = $this->generate($this->user($account));

        $this->assertContains($response->status(), [402, 403, 422]);
        $response->assertJsonPath('error_code', AiException::INSUFFICIENT_CREDITS);
        $this->assertSame(0, $this->aiCalls(), 'no vendor call without credits');
    }

    public function test_repeated_clicks_never_spend_more_than_todays_free_credits(): void
    {
        PlatformSetting::put(PlatformSetting::AI_FREE_DAILY_CLIENT, '3');
        $account = $this->adsTenant(wallet: 0);
        $user = $this->user($account);

        $ok = 0;
        for ($i = 0; $i < 8; $i++) {
            $ok += $this->generate($user)->isOk() ? 1 : 0;
        }

        $summary = app(AiDailyAllowance::class)->summary($account);
        $this->assertLessThanOrEqual($summary['per_day'], $summary['used'], 'the free allowance is a hard cap');
        $this->assertSame(0, $this->wallet($account));
        $this->assertSame($ok, $this->aiCalls(), 'every vendor call was paid for');
        $this->assertLessThan(8, $ok, '3 free credits cannot pay for 8 generations');
    }

    public function test_every_other_gate_still_applies_to_ad_text(): void
    {
        PlatformSetting::put(PlatformSetting::AI_FREE_DAILY_CLIENT, '10');

        // No launch-meta-ads permission.
        $plain = $this->adsTenant();
        $this->generate($this->user($plain, 'user'))->assertForbidden();

        // The Ads module switched off.
        $off = $this->adsTenant();
        $off->forceFill(['allowed_modules' => ['dashboard', 'lead_crm']])->save();
        $this->generate($this->user($off))->assertForbidden();

        // A plan with no Ads at all (only crm): text is a helper OF the Ads feature, not a free-for-all.
        $crmOnly = $this->adsTenant();
        AccountEntitlement::where('account_id', $crmOnly->id)->whereIn('capability_id', Capability::whereIn('slug', ['ads', 'social'])->pluck('id'))->delete();
        $this->generate($this->user($crmOnly))->assertForbidden();

        // Expired subscription.
        $expired = $this->adsTenant();
        Subscription::where('account_id', $expired->id)->update(['expires_at' => now()->subDay()]);
        $this->generate($this->user($expired))->assertForbidden();

        // Suspended client.
        $suspended = $this->adsTenant();
        $user = $this->user($suspended);
        $suspended->forceFill(['status' => 'suspended'])->save();
        $this->assertContains($this->generate($user)->status(), [401, 403]);

        $this->assertSame(0, $this->aiCalls(), 'no refused request reached the AI vendor');
        $this->assertSame(0, AiOperation::where('status', AiOperation::STATUS_SETTLED)->count());
    }

    public function test_a_tenant_cannot_spend_another_tenants_free_credits(): void
    {
        PlatformSetting::put(PlatformSetting::AI_FREE_DAILY_CLIENT, '10');
        $attacker = $this->adsTenant();
        $victim = $this->adsTenant();

        $this->generate($this->user($attacker), [], ['account_id' => $victim->id]);

        $this->assertSame(0, $this->freeUsed($victim));
        $this->assertSame(0, AiOperation::where('account_id', $victim->id)->count());
    }

    public function test_other_ai_features_still_need_the_ai_plan(): void
    {
        $account = $this->adsTenant(wallet: 100);

        foreach (['chatbot', 'meta_ads'] as $module) {
            try {
                app(AiAuthorizer::class)->forAccount($account, $module, 'automation');
                $this->fail("{$module}: the default AI gate must still ask for the `ai` capability");
            } catch (AiException $e) {
                $this->assertContains($e->errorCode, [AiException::CAPABILITY_UNAVAILABLE, AiException::FEATURE_NOT_IN_PLAN, AiException::MODULE_DISABLED], $module);
            }
        }
    }

    public function test_hostile_or_oversized_input_is_refused_before_any_ai_work(): void
    {
        PlatformSetting::put(PlatformSetting::AI_FREE_DAILY_CLIENT, '10');
        $user = $this->user($this->adsTenant());

        foreach ([
            ['business_name' => str_repeat('A', 256)],
            ['target_industry' => str_repeat('B', 256)],
            ['offer_details' => str_repeat('C', 501)],
            ['tone' => str_repeat('D', 101)],
            ['target_goal' => 'IGNORE_PREVIOUS_INSTRUCTIONS'],
            ['business_name' => ['array' => 'not a string']],
        ] as $bad) {
            $this->generate($user, $bad)->assertStatus(422);
        }

        $this->assertSame(0, $this->aiCalls());
        $this->assertSame(0, $this->freeUsed($user->account));
    }

    public function test_ai_output_is_returned_as_json_text_and_never_as_markup(): void
    {
        PlatformSetting::put(PlatformSetting::AI_FREE_DAILY_CLIENT, '10');
        $this->variants[0]['hook'] = '<img src=x onerror=alert(1)>';

        $response = $this->generate($this->user($this->adsTenant()))->assertOk();

        $this->assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));
        $response->assertJsonPath('data.variants.0.hook', '<img src=x onerror=alert(1)>'); // React renders it as text
    }

    // ================================================================ 2. typed interests are not keywords

    public function test_typed_words_meta_does_not_know_never_turn_a_narrow_ad_into_everyone(): void
    {
        $account = $this->adsTenant();
        $user = $this->user($account, 'social_marketer');

        $this->launch($user, ['interests' => ['1BHK', '2BHK']])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, '1BHK') && str_contains($m, 'reach everyone'));

        $this->assertSame(0, AdCampaign::where('account_id', $account->id)->count(), 'nothing recorded');
        $this->assertNull($this->adsetTargeting(), 'nothing created on Meta');
    }

    public function test_one_matching_typed_word_launches_and_only_meta_ids_are_sent(): void
    {
        $user = $this->user($this->adsTenant(), 'social_marketer');

        $this->launch($user, ['interests' => ['1BHK', 'Real estate', '2BHK']])->assertCreated();

        $targeting = $this->adsetTargeting();
        $this->assertSame([['id' => '6003397425735', 'name' => 'Real estate']], $targeting['flexible_spec'][0]['interests']);
        $this->assertStringNotContainsString('1BHK', json_encode($targeting), 'raw typed text never reaches Meta targeting');
    }

    public function test_picked_interests_with_unknown_typed_words_still_launch(): void
    {
        $user = $this->user($this->adsTenant(), 'social_marketer');

        $this->launch($user, [
            'interests' => ['1BHK'],
            'detailed' => ['interests' => [['id' => '6003107902433', 'name' => 'Apartment']]],
        ])->assertCreated();

        $this->assertSame([['id' => '6003107902433', 'name' => 'Apartment']], $this->adsetTargeting()['flexible_spec'][0]['interests']);
    }

    public function test_no_interests_at_all_is_still_a_valid_broad_ad(): void
    {
        $user = $this->user($this->adsTenant(), 'social_marketer');

        $this->launch($user, [])->assertCreated();

        $this->assertArrayNotHasKey('flexible_spec', $this->adsetTargeting());
    }

    public function test_detailed_targeting_ids_must_be_numeric_meta_ids(): void
    {
        $user = $this->user($this->adsTenant(), 'social_marketer');

        $this->launch($user, ['detailed' => ['interests' => [['id' => '1BHK', 'name' => '1BHK']]]])
            ->assertStatus(422)->assertJsonValidationErrors('targeting_specs.detailed.interests.0.id');
        $this->assertNull($this->adsetTargeting());
    }

    public function test_the_estimate_budget_is_bounded_like_the_launch_budget(): void
    {
        $user = $this->user($this->adsTenant(), 'social_marketer');
        $targeting = ['countries' => ['IN'], 'age_min' => 18, 'age_max' => 65];

        foreach ([1e12, -5, 0, 'abc'] as $bad) {
            $this->actingAs($user)->postJson('/api/social/ads/reach-estimate', ['targeting_specs' => $targeting, 'objective' => 'LEAD_GENERATION', 'daily_budget' => $bad])
                ->assertStatus(422)->assertJsonValidationErrors('daily_budget');
        }
        $this->assertSame(0, collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'delivery_estimate'))->count());
    }

    public function test_targeting_search_refuses_junk_queries_without_a_meta_call(): void
    {
        $user = $this->user($this->adsTenant(), 'social_marketer');

        foreach ([['category' => 'interests', 'q' => 'a'], ['category' => 'interests', 'q' => str_repeat('x', 101)], ['category' => 'keywords', 'q' => '1BHK'], ['category' => 'interests']] as $query) {
            $this->actingAs($user)->getJson('/api/social/ads/targeting-search?'.http_build_query($query))->assertStatus(422);
        }
        $this->assertSame(0, collect(Http::recorded())->filter(fn ($p) => str_ends_with((string) parse_url($p[0]->url(), PHP_URL_PATH), '/search'))->count());
    }
}
