<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AiOperation;
use App\Models\CreditLedgerEntry;
use App\Models\CreditReservation;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Billing\InvoiceCreditService;
use App\Services\Credits\CreditService;
use App\Support\PlanCatalog;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Phase 8 Task 6 — the AI Ad Copywriter (POST /api/social/ai/generate) is a
 * metered consumer of the central AI system:
 *
 *   controller → AiAuthorizer (target account, meta_ads, launch-meta-ads, ai)
 *              → CopywriterService → MeteredAiService → AiService → AiManager → provider
 *
 * Driven over real HTTP with the real OpenAI provider behind Http::fake, so
 * every assertion about vendor traffic is about what actually leaves the
 * app. Pricing: 1000 tokens / credit, minimum 1.
 */
class AdCopywriterMeteredAiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/social/ai/generate';

    private const OPENAI = 'https://api.openai.com/v1/chat/completions';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        config([
            'ai.default' => 'openai', 'ai.enabled' => ['openai', 'anthropic'], 'ai.retries' => 0,
            'ai.providers.openai.api_key' => 'sk-test-copywriter', 'ai.providers.openai.model' => 'gpt-test',
            'ai.providers.openai.base_url' => 'https://api.openai.com/v1',
            'ai.credits.tokens_per_credit' => 1000, 'ai.credits.minimum_per_operation' => 1, 'ai.credits.missing_usage' => 'minimum',
            // The old chain's Gemini sources: any of them must no longer produce a Gemini call.
            'services.gemini.key' => 'gemini-env-key',
        ]);
    }

    // ------------------------------------------------------------------ fixtures

    // Plan restructure (2026-10-15): the copywriter lives in Meta Ads, which a client's menu opens only when its plan
    // sells `ads` — Business (ads + ai) is the plan these tests buy.
    private function tenant(string $planKey = 'business', array $attributes = [], int $credits = 100): Account
    {
        $account = Account::factory()->create($attributes);
        $plan = PlanCatalog::find($planKey);
        $invoice = Invoice::create([
            'account_id' => $account->id, 'invoice_number' => 'INV-'.uniqid(), 'plan_key' => $planKey,
            'plan_label' => $plan['label'], 'amount' => $plan['price'], 'tax_amount' => 0,
            'total_amount' => $plan['price'], 'currency' => 'INR', 'payment_gateway' => 'razorpay',
            'gateway_order_id' => 'order_'.uniqid(), 'gateway_payment_id' => null, 'status' => 'pending',
            'paid_at' => null, 'gateway_raw_response' => null,
        ]);
        app(InvoiceCreditService::class)->markPaidAndCreditQuota($invoice->id, 'pay_'.uniqid());
        if ($credits > 0) {
            app(CreditService::class)->grant($account, $credits, 'test:grant:'.uniqid());
        }

        return $account->fresh();
    }

    private function user(?Account $account, string $role = 'admin'): User
    {
        $user = User::factory()->create(['account_id' => $account?->id, 'is_active' => true]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'business_name' => 'Sunrise Dental', 'target_industry' => 'Healthcare',
            'offer_details' => 'Free first check-up', 'target_goal' => 'PAID_LEAD_AD', 'tone' => 'Professional',
        ], $overrides);
    }

    /** @param list<array<string, string>>|null $variants */
    private function openAiAnswers(?array $variants = null, int $status = 200, int $in = 700, int $out = 600, ?array $answer = null): void
    {
        $variants ??= array_map(fn ($i) => ['hook' => "Hook {$i}", 'caption' => "Caption {$i}", 'cta' => "CTA {$i}"], range(1, 5));

        Http::fake([
            'api.openai.com/*' => $status === 200
                ? Http::response(['model' => 'gpt-test', 'choices' => [['message' => ['content' => json_encode($answer ?? ['variants' => $variants])], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out]], 200)
                : Http::response(['error' => ['message' => 'upstream exploded: sk-test-copywriter']], $status),
            '*' => Http::response(['unexpected' => true], 500),
        ]);
    }

    private const BRIEF = [
        'mode' => 'autofill', 'objective' => 'LEAD_GENERATION', 'language' => 'English',
        'intent' => 'Request an appointment', 'format' => 'single', 'include_form' => true,
    ];

    public function test_campaign_advice_is_tenant_scoped_metered_and_has_no_lead_or_campaign_names(): void
    {
        $this->openAiAnswers(answer: ['performance' => 'Check clicks', 'budget' => 'Hold', 'audience' => 'Test broad', 'creative' => 'Test headline']);
        $account = $this->tenant();
        $campaign = \App\Models\AdCampaign::create(['account_id' => $account->id, 'name' => 'Private name',
            'objective' => 'LEAD_GENERATION', 'status' => 'ACTIVE', 'daily_budget' => 100]);
        $url = '/api/social/ai/analyse';
        $input = ['campaign_id' => $campaign->id];
        $this->actingAs($this->user($this->tenant()))->postJson($url, $input)->assertNotFound();
        $this->actingAs($this->user($account))->postJson($url, $input)->assertUnprocessable();
        Http::assertNothingSent();
        \App\Models\AdCampaignDailyMetric::create(['account_id' => $account->id, 'ad_campaign_id' => $campaign->id,
            'metric_date' => now()->toDateString(), 'spend' => 50, 'clicks' => 3, 'leads' => 1, 'impressions' => 250]);
        $this->postJson($url, $input)->assertOk()->assertJsonPath('data.advice.budget', 'Hold');
        Http::assertSent(fn ($r) => !str_contains(json_encode($r['messages']), 'Private name'));
        $this->assertSame([98, 0], $this->balance($account));
        $this->assertEquals(100, $campaign->refresh()->daily_budget);
    }

    public function test_admin_login_and_full_campaign_from_a_tenant_photo_and_long_brief_with_platform_key(): void
    {
        \App\Models\PlatformSetting::put(\App\Models\PlatformSetting::AI_FREE_DAILY_CLIENT, '10');
        $account = $this->tenant(attributes: ['account_type' => 'client'], credits: 0);
        $user = $this->user($account);
        config(['ai.default' => null, 'ai.providers.openai.api_key' => null, 'social.media.disk' => 'public']);
        \App\Models\AiProviderSettings::create(['provider' => 'openai', 'is_enabled' => true, 'api_key' => 'test-platform-only']);
        \Illuminate\Support\Facades\Storage::fake('public');
        $result = [
            'campaign_name' => 'Meridian | Sion | Enquiries', 'business_name' => 'TransIndia Meridian', 'industry' => 'Housing',
            'areas' => [['name' => 'Sion', 'region' => 'Maharashtra', 'country_code' => 'IN']],
            'start_time' => '18:30', 'rationale' => 'Try an evening slot for viewing plans.',
            'headline' => 'Explore homes in Sion', 'primary_text' => 'Compare 2 and 3 BHK layouts. Request a visit.',
            'button' => 'LEARN_MORE', 'form' => [
                'name' => 'Meridian enquiries', 'intro' => 'Explore the layouts', 'description' => 'Ask our team for availability.',
                'thanks' => 'Thanks for your enquiry', 'questions' => [['label' => 'Preferred layout?', 'options' => ['2 BHK', '3 BHK']]],
            ],
        ];
        $this->openAiAnswers(answer: $result + ['daily_budget' => 5000, 'ad_account_id' => 99, 'link_url' => 'https://invalid.example',
            'interests' => [' Apartment (property) ', 'apartment (property)', 'Housing', ['id' => '123'], '1234567', 'https://invalid.example']]);
        $result['interests'] = ['Apartment (property)', 'Housing'];
        $token = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk()->json('token');
        $this->assertNotEmpty($token);
        $path = $this->withToken($token)->post('/api/social/media/upload', [
            'media' => \Illuminate\Http\UploadedFile::fake()->image('creative.jpg', 200, 100),
        ], ['Accept' => 'application/json'])->assertSuccessful()->json('data.path');
        $input = ['mode' => 'campaign', 'image_path' => $path, 'offer_details' => str_repeat('TransIndia Meridian in Sion. ', 30),
            'target_goal' => 'PAID_LEAD_AD', 'tone' => 'Professional'] + self::BRIEF;
        $this->withToken($token)->postJson(self::URL, ['image_path' => 'social-media/999/test.jpg'] + $input)->assertUnprocessable();
        Http::assertNothingSent();
        $this->withToken($token)->postJson(self::URL, $input)->assertOk()
            ->assertExactJson(['data' => ['provider' => 'openai', 'draft' => $result]]);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer test-platform-only')
            && str_contains($r['messages'][0]['content'], 'Include interests')
            && str_starts_with(collect($r['messages'])->last()['content'][1]['image_url']['url'], 'data:image/jpeg;base64,'));
        Http::assertSentCount(1);
        $this->assertSame([0, 0], $this->balance($account));
        $this->assertDatabaseCount('ad_campaigns', 0);
    }

    public function test_campaign_traffic_uses_launch_permission_and_discards_a_form_and_untrusted_fields(): void
    {
        $user = $this->user($this->tenant());
        $user->syncRoles([]);
        $user->givePermissionTo('social_ads.launch');
        $answer = [
            'headline' => 'Compare courses', 'primary_text' => 'Visit our website to compare course schedules.',
            'button' => 'LEARN_MORE', 'business_name' => 'City Training', 'industry' => 'Education',
            'campaign_name' => 'Course visits', 'areas' => [], 'start_time' => '11:00', 'rationale' => 'Test late mornings.',
        ];
        $this->openAiAnswers(answer: $answer + ['form' => ['name' => 'Unwanted'], 'budget' => 300]);
        $this->actingAs($user)->postJson(self::URL, $this->payload([
            'mode' => 'campaign', 'objective' => 'TRAFFIC', 'offer_details' => 'City Training course schedules',
        ] + self::BRIEF))->assertOk()->assertExactJson(['data' => ['provider' => 'openai', 'draft' => $answer]]);
    }

    public function test_vision_requests_keep_the_image_in_provider_media_blocks(): void
    {
        $text = '{"headline":"Draft"}';
        Http::fake(['*' => Http::response([
            'content' => [['type' => 'text', 'text' => $text]],
            'candidates' => [['content' => ['parts' => [['text' => $text]]]]],
            'choices' => [['message' => ['content' => $text]]],
        ])]);
        $request = new \App\Services\Ai\Data\AiRequest(prompt: 'Course', image: ['mime' => 'image/jpeg', 'data' => 'YWJj']);
        $config = ['model' => 'test', 'api_key' => 'test', 'base_url' => 'https://test.invalid'];
        foreach ([
            new \App\Services\Ai\Providers\GeminiProvider($config),
            new \App\Services\Ai\Providers\GroqProvider($config),
            new \App\Services\Ai\Providers\AnthropicProvider($config),
        ] as $provider) {
            $this->assertSame('Draft', $provider->generateStructured($request)->data['headline']);
        }
        Http::assertSent(fn ($r) => data_get($r->data(), 'contents.0.parts.1.inlineData.data') === 'YWJj');
        Http::assertSent(fn ($r) => data_get($r->data(), 'messages.1.content.1.image_url.url') === 'data:image/jpeg;base64,YWJj');
        Http::assertSent(fn ($r) => data_get($r->data(), 'messages.0.content.0.source.data') === 'YWJj');
    }

    public function test_autofill_gives_an_industry_specific_editable_form_and_only_charges_once(): void
    {
        $draft = ['headline' => 'Request a dental appointment', 'primary_text' => 'Ask about your first check-up.',
            'button' => 'CONTACT_US', 'form' => [
                'name' => 'Sunrise appointments', 'intro' => 'Request a visit', 'description' => 'We will call to arrange your visit.',
                'thanks' => 'Thanks for your request', 'questions' => [['label' => 'Preferred time?', 'options' => ['Morning', 'Evening']]],
            ]];
        $this->openAiAnswers(answer: $draft + ['budget' => 500]);
        $account = $this->tenant();
        $user = $this->user($account);
        $headers = ['Idempotency-Key' => 'autofill-appointment-123'];
        $this->generate($user, [], $headers, self::BRIEF)
            ->assertOk()->assertExactJson(['data' => ['provider' => 'openai', 'draft' => $draft]]);
        $this->generate($user, [], $headers, self::BRIEF)->assertStatus(409);
        Http::assertSent(fn ($r) => str_contains(json_encode($r['messages']), 'Healthcare') &&
            str_contains(json_encode($r['messages']), 'Request an appointment'));
        $this->assertSame([98, 0], $this->balance($account));
        $this->assertSame([self::OPENAI], $this->vendorCalls());
    }

    public function test_traffic_autofill_respects_client_and_does_not_create_a_form(): void
    {
        $draft = ['headline' => 'Find your next course', 'primary_text' => 'Browse our courses online.', 'button' => 'LEARN_MORE'];
        $this->openAiAnswers(answer: $draft + ['form' => ['name' => 'unwanted']]);
        $this->generate($this->user($this->tenant()), [], [], array_replace(self::BRIEF, [
            'business_name' => 'Sky Learning', 'target_industry' => 'Education', 'offer_details' => 'Online classes',
            'objective' => 'TRAFFIC', 'intent' => 'Website visits', 'include_form' => false,
        ]))->assertOk()->assertJsonPath('data.draft', $draft);
        Http::assertSent(fn ($r) => str_contains(json_encode($r['messages']), 'Sky Learning') &&
            str_contains(json_encode($r['messages']), 'visit the website') && !str_contains(json_encode($r['messages']), 'Dental'));
    }

    public function test_autofill_rejects_unusable_output_without_charging(): void
    {
        $this->openAiAnswers(answer: ['headline' => 'Click', 'primary_text' => 'https://example.org', 'button' => 'SHOP_NOW']);
        $account = $this->tenant();
        $user = $this->user($account);
        $this->generate($user, [], [], ['objective' => 'BAD'] + self::BRIEF)->assertUnprocessable();
        $this->assertEmpty($this->vendorCalls());
        $this->assertFalse($this->generate($user, [], [], self::BRIEF)->isSuccessful());
        $this->assertSame([100, 0], $this->balance($account));
    }

    public function test_gemini_campaign_timeout_is_one_attempt_and_releases_the_credit_hold(): void
    {
        config([
            'ai.default' => 'gemini', 'ai.enabled' => ['gemini'], 'ai.retries' => 2,
            'ai.providers.gemini.api_key' => 'test-only', 'ai.providers.gemini.model' => 'gemini-3.6-flash',
            'ai.timeout' => 30, 'ai.gemini_campaign_timeout' => 70, 'ai.credits.stale_after_seconds' => 900,
        ]);
        $attempts = [];
        Http::fake(function ($request, $options) use (&$attempts) {
            $attempts[] = [$options['timeout'], $request['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null];
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timeout with private details');
        });
        $account = $this->tenant();
        $this->generate($this->user($account), payload: ['mode' => 'campaign'] + self::BRIEF)
            ->assertStatus(504)->assertJsonPath('error_code', 'AI_PROVIDER_TIMEOUT')
            ->assertJsonPath('message', 'WapHub timed out waiting for Gemini (request limit 70s). Try again later.');
        $this->assertSame([[70, 'LOW']], $attempts);
        $this->assertSame([100, 0], $this->balance($account));
    }

    private function vendorCalls(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0]->url())->values()->all();
    }

    private function balance(Account $account): array
    {
        $b = app(CreditService::class)->balance($account);

        return [$b['balance'], $b['reserved']];
    }

    private function generate(User $user, array $query = [], array $headers = [], array $payload = [])
    {
        return $this->actingAs($user)->withHeaders($headers)->postJson(self::URL.($query ? '?'.http_build_query($query) : ''), $this->payload($payload));
    }

    // ==================================================================
    // Successful generation
    // ==================================================================

    public function test_generation_runs_through_the_metered_ai_path_and_keeps_the_response_contract(): void
    {
        $this->openAiAnswers();
        $account = $this->tenant();

        $response = $this->generate($this->user($account))->assertOk();

        $response->assertExactJson(['data' => [
            'provider' => 'openai',
            'variants' => array_map(fn ($i) => ['hook' => "Hook {$i}", 'caption' => "Caption {$i}", 'cta' => "CTA {$i}"], range(1, 5)),
        ]]);

        // Exactly one vendor call, through the provider layer, carrying the unchanged prompts.
        $this->assertSame([self::OPENAI], $this->vendorCalls(), 'no Gemini / other vendor traffic');
        Http::assertSent(function (HttpRequest $r) {
            $messages = collect($r['messages']);

            return $r['model'] === 'gpt-test' && ($r['response_format']['type'] ?? null) === 'json_object'
                && str_contains($messages->firstWhere('role', 'system')['content'], 'You are an expert Meta (Facebook / Instagram) Ads copywriter')
                && str_contains($messages->last()['content'], 'Business/Product: "Sunrise Dental". Target industry: "Healthcare". Current offer or promotion: "Free first check-up". Tone: "Professional".')
                && str_contains($messages->last()['content'], 'PAID Meta Lead Ad');
        });

        // Credits: 700 + 600 tokens → 2 credits, from the tenant's own account, through the ledger.
        $this->assertSame([98, 0], $this->balance($account));
        $op = AiOperation::sole();
        $this->assertSame([$account->id, 'ads.copywriter', 'ads', 'settled', 2, 'openai'], [$op->account_id, $op->operation, $op->source, $op->status, $op->credits_charged, $op->provider]);
        $this->assertSame(1, CreditLedgerEntry::where('account_id', $account->id)->where('type', 'consumption')->count());
        $this->assertSame((int) $op->consumption_entry_id, (int) CreditLedgerEntry::where('type', 'consumption')->value('id'));
    }

    public function test_the_existing_variant_validation_is_unchanged(): void
    {
        // 6 variants, one incomplete: capped at 5 first, the incomplete one dropped.
        $this->openAiAnswers([
            ['hook' => 'A', 'caption' => 'a', 'cta' => '1'], ['hook' => 'B', 'caption' => 'b'],
            ['hook' => 'C', 'caption' => 'c', 'cta' => '3'], ['hook' => 'D', 'caption' => 'd', 'cta' => '4'],
            ['hook' => 'E', 'caption' => 'e', 'cta' => '5'], ['hook' => 'F', 'caption' => 'f', 'cta' => '6'],
        ]);

        $variants = $this->generate($this->user($this->tenant()))->assertOk()->json('data.variants');

        $this->assertSame(['A', 'C', 'D', 'E'], array_column($variants, 'hook'));
    }

    public function test_the_request_validation_is_unchanged(): void
    {
        Http::fake();
        $user = $this->user($this->tenant());

        $this->generate($user, payload: ['target_goal' => 'BILLBOARD'])->assertStatus(422)->assertJsonValidationErrors('target_goal');
        $this->generate($user, payload: ['business_name' => ''])->assertStatus(422)->assertJsonValidationErrors('business_name');
        Http::assertNothingSent();
        $this->assertSame(0, AiOperation::count());
    }

    public function test_no_prompt_or_copy_is_persisted(): void
    {
        $this->openAiAnswers();
        $this->generate($this->user($this->tenant()))->assertOk();

        $dump = json_encode([AiOperation::all()->toArray(), CreditLedgerEntry::all()->toArray(), CreditReservation::all()->toArray()]);
        foreach (['Sunrise Dental', 'Free first check-up', 'Hook 1', 'sk-test'] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }

    // ==================================================================
    // Authorization: Ads permission + module AND the ai capability
    // ==================================================================

    public function test_missing_the_ads_permission_is_refused_before_any_ai_work(): void
    {
        Http::fake();

        $this->generate($this->user($this->tenant(), 'user'))->assertStatus(403);

        Http::assertNothingSent();
        $this->assertSame(0, AiOperation::count());
    }

    public function test_a_plan_without_the_ads_feature_is_refused(): void
    {
        Http::fake();
        $starter = $this->tenant('starter'); // no Ads in the plan, though the admin role holds launch-meta-ads

        $this->generate($this->user($starter))->assertStatus(403);

        Http::assertNothingSent();
        $this->assertSame([100, 0], $this->balance($starter));
    }

    /** 2026-12-05 (owner): ad TEXT is a basic writing helper — the Ads plan writes copy without the `ai` capability. */
    public function test_the_ads_plan_writes_ad_text_without_the_ai_capability(): void
    {
        $this->openAiAnswers();
        $ads = $this->tenant(); // a plan with Ads, then the `ai` capability taken away (as on the ₹1,499 Ads + CRM plan)
        \App\Models\AccountEntitlement::where('account_id', $ads->id)->where('capability_id', \App\Models\Capability::where('slug', 'ai')->value('id'))->delete();
        $ads = $ads->fresh();
        $this->assertFalse(app(\App\Services\Access\AccessControlService::class)->canTenant($ads, 'ai'));

        $this->generate($this->user($ads))->assertOk()->assertJsonCount(5, 'data.variants');
        $this->assertSame(1, AiOperation::where('account_id', $ads->id)->count());
    }

    public function test_the_meta_ads_module_is_enforced(): void
    {
        Http::fake();
        $account = $this->tenant('business');
        // QA fixes (2026-10-14): paying for a plan resets an earlier checklist, so the
        // switch-off is made after the purchase, as a Super Admin would.
        $account->forceFill(['allowed_modules' => ['dashboard', 'lead_crm']])->save();

        $this->generate($this->user($account))->assertStatus(403)->assertJsonPath('error_code', 'MODULE_DISABLED');
        Http::assertNothingSent();
    }

    public function test_a_social_marketer_with_the_ads_permission_is_allowed(): void
    {
        $this->openAiAnswers();

        $this->generate($this->user($this->tenant(), 'social_marketer'))->assertOk()->assertJsonPath('data.provider', 'openai');
    }

    // ==================================================================
    // Target account / who pays
    // ==================================================================

    /**
     * Owner rule (2026-10-13, replacing 2026-09-30): the Super Admin's AI use is unlimited and
     * free -- with no client (their Platform account) or for a selected client, nobody's
     * credits are used. The operation is still recorded against the account, at 0 credits.
     */
    public function test_a_super_admin_is_never_charged_with_or_without_a_selected_client(): void
    {
        $this->openAiAnswers();
        $client = $this->tenant();
        $platform = $this->tenant('business', ['account_type' => 'super_admin']);
        $superAdmin = $this->user(null, 'super_admin');

        $this->generate($superAdmin)->assertOk();
        $this->assertSame([100, 0], $this->balance($platform));

        $this->generate($superAdmin, ['account_id' => $client->id])->assertOk();

        $this->assertSame([100, 0], $this->balance($client), 'the client is not charged for the Super Admin');
        $this->assertSame([100, 0], $this->balance($platform));
        $latest = AiOperation::query()->latest('id')->first();
        $this->assertSame([$client->id, $superAdmin->id, 0], [$latest->account_id, $latest->actor_user_id, (int) $latest->credits_charged]);
    }

    public function test_an_agent_acting_for_its_sub_client_bills_the_sub_client_only(): void
    {
        $this->openAiAnswers();
        $agent = $this->tenant('business', ['account_type' => 'agent']);
        $sub = $this->tenant('business', ['agent_id' => $agent->id]);
        $stranger = $this->tenant();
        $agentUser = $this->user($agent);

        $this->generate($agentUser, ['account_id' => $sub->id])->assertOk();
        $this->assertSame([[98, 0], [100, 0]], [$this->balance($sub), $this->balance($agent)]);

        $this->generate($agentUser, ['account_id' => $stranger->id])->assertStatus(404);
        $this->assertSame([100, 0], $this->balance($stranger));
    }

    public function test_a_tenant_user_cannot_bill_another_account(): void
    {
        $this->openAiAnswers();
        $mine = $this->tenant();
        $theirs = $this->tenant();

        // A tenant's ?account_id= is ignored by tenant isolation: their own account pays.
        $this->generate($this->user($mine), ['account_id' => $theirs->id])->assertOk();

        $this->assertSame([[98, 0], [100, 0]], [$this->balance($mine), $this->balance($theirs)]);
    }

    // ==================================================================
    // Credits
    // ==================================================================

    public function test_insufficient_credits_stop_the_vendor_call(): void
    {
        $this->openAiAnswers();
        $account = $this->tenant('business', [], 1); // the hold for this prompt is several credits
        $ledger = CreditLedgerEntry::count();

        $this->generate($this->user($account))->assertStatus(422)->assertJsonPath('error_code', 'INSUFFICIENT_CREDITS')->assertJsonPath('success', false);

        $this->assertSame([], $this->vendorCalls(), 'no vendor request');
        $this->assertSame($ledger, CreditLedgerEntry::count(), 'no partial debit');
        $this->assertSame([1, 0], $this->balance($account));
    }

    public function test_a_retry_with_the_same_idempotency_key_is_never_charged_twice(): void
    {
        $this->openAiAnswers();
        $account = $this->tenant();
        $user = $this->user($account);

        $this->generate($user, headers: ['Idempotency-Key' => 'adcopy-click-1'])->assertOk();
        $this->generate($user, headers: ['Idempotency-Key' => 'adcopy-click-1'])->assertStatus(409)->assertJsonPath('error_code', 'AI_OPERATION_DUPLICATE');

        $this->assertCount(1, $this->vendorCalls());
        $this->assertSame([98, 0], $this->balance($account));

        // A new click (new key) is a new generation.
        $this->generate($user, headers: ['Idempotency-Key' => 'adcopy-click-2'])->assertOk();
        $this->assertSame([96, 0], $this->balance($account));
    }

    public function test_a_duplicate_submission_without_a_key_is_charged_once(): void
    {
        $this->openAiAnswers();
        $this->freezeSecond();
        $account = $this->tenant();
        $user = $this->user($account);

        $this->generate($user)->assertOk();
        $this->generate($user)->assertStatus(409);
        $this->assertSame([98, 0], $this->balance($account));

        // Different input is a different operation; the same input later is too.
        $this->generate($user, payload: ['tone' => 'Urgent'])->assertOk();
        $this->travel(11)->seconds();
        $this->generate($user)->assertOk();
        $this->assertSame([94, 0], $this->balance($account));
    }

    public function test_two_users_of_one_account_never_collide(): void
    {
        $this->openAiAnswers();
        $this->freezeSecond();
        $account = $this->tenant();

        $this->generate($this->user($account), headers: ['Idempotency-Key' => 'k'])->assertOk();
        $this->generate($this->user($account), headers: ['Idempotency-Key' => 'k'])->assertOk();

        $this->assertSame([96, 0], $this->balance($account));
    }

    public function test_an_invalid_idempotency_key_is_refused(): void
    {
        Http::fake();

        $this->generate($this->user($this->tenant()), headers: ['Idempotency-Key' => str_repeat('x', 101)])->assertStatus(422);
        $this->generate($this->user($this->tenant()), headers: ['Idempotency-Key' => 'has spaces'])->assertStatus(422);
        Http::assertNothingSent();
    }

    // ==================================================================
    // Provider failure — the existing template fallback, never charged
    // ==================================================================

    public function test_a_provider_failure_still_answers_with_templates_and_charges_nothing(): void
    {
        $this->openAiAnswers(status: 500);
        $account = $this->tenant();

        $response = $this->generate($this->user($account))->assertOk();

        $this->assertSame('template', $response->json('data.provider'));
        $this->assertCount(5, $response->json('data.variants'));
        $this->assertSame('Introducing Sunrise Dental — Built for Healthcare Excellence.', $response->json('data.variants.0.hook'), 'the unchanged Professional template bank');
        $this->assertSame([100, 0], $this->balance($account), 'hold released, nothing consumed');
        $this->assertSame(['failed', 'AI_PROVIDER_FAILED'], [AiOperation::sole()->status, AiOperation::sole()->error_code]);
        $this->assertSame('released', CreditReservation::findOrFail(AiOperation::sole()->reservation_id)->status);
        $this->assertStringNotContainsString('sk-test', $response->getContent());
    }

    public function test_an_answer_without_a_usable_variant_is_not_charged(): void
    {
        $this->openAiAnswers([['hook' => 'only a hook']]);
        $account = $this->tenant();

        $this->assertSame('template', $this->generate($this->user($account))->assertOk()->json('data.provider'));
        $this->assertSame([100, 0], $this->balance($account));
        $this->assertSame('AI_MALFORMED_RESPONSE', AiOperation::sole()->error_code);
    }

    public function test_with_no_ai_provider_configured_the_template_engine_answers_uncharged(): void
    {
        Http::fake();
        config(['ai.default' => null]);
        $account = $this->tenant();

        $response = $this->generate($this->user($account), payload: ['target_goal' => 'ORGANIC_POST', 'tone' => 'Urgent'])->assertOk();

        $this->assertSame('template', $response->json('data.provider'));
        $this->assertSame('Comment Below', $response->json('data.variants.0.cta'), 'the unchanged organic CTA bank');
        Http::assertNothingSent();
        $this->assertSame(0, AiOperation::count());
        $this->assertSame([100, 0], $this->balance($account));
    }

    public function test_a_tenant_gemini_key_no_longer_causes_a_direct_gemini_call(): void
    {
        $this->openAiAnswers();
        $account = $this->tenant();
        $account->forceFill(['gemini_api_key' => 'tenant-gemini-key'])->save();

        $this->generate($this->user($account))->assertOk()->assertJsonPath('data.provider', 'openai');
        $this->assertSame([self::OPENAI], $this->vendorCalls());
    }

    // ==================================================================
    // Boundaries (static)
    // ==================================================================

    public function test_the_copywriter_knows_no_vendor_and_no_credit_ledger(): void
    {
        $code = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', file_get_contents(app_path('Services/Ai/CopywriterService.php')));

        foreach (['Http::', 'config(', 'generativelanguage', 'api.openai.com', 'api.anthropic.com', 'Credit', 'reserve(', 'settle(', 'SocialProviderConfig', 'gemini_api_key'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $code, "CopywriterService must not reference {$forbidden}");
        }
        $this->assertStringContainsString('MeteredAiService', $code);
        $this->assertStringNotContainsString('credits', strtolower($code), 'no copywriter-specific price');
    }
}
