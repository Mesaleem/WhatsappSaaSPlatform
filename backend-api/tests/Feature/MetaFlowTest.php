<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\MetaFlow;
use App\Models\Plan;
use App\Models\User;
use App\Models\WhatsAppSession;
use App\Services\Billing\InvoiceCreditService;
use App\Services\Credits\CreditService;
use App\Services\WhatsApp\MetaFlowJson;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Meta WhatsApp Flows with AI (owner request 2026-10-18): Meta plans only; drafts checked locally,
 * sent to the client's own WhatsApp Business Account, published, previewed, copied and removed;
 * AI writes the Flow JSON from a description (AI credits).
 */
class MetaFlowTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/whatsapp/meta-flows';

    private const OPENAI = 'https://api.openai.com/v1/chat/completions';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        config([
            'ai.default' => 'openai', 'ai.enabled' => ['openai'], 'ai.retries' => 0,
            'ai.providers.openai.api_key' => 'sk-test-flow', 'ai.providers.openai.model' => 'gpt-test',
            'ai.providers.openai.base_url' => self::OPENAI,
            'ai.credits.tokens_per_credit' => 1000, 'ai.credits.minimum_per_operation' => 1, 'ai.credits.missing_usage' => 'minimum',
        ]);
    }

    private function adminOn(string $slug, bool $metaConnected = true): User
    {
        $account = Account::factory()->create(['account_type' => 'client']);
        $plan = Plan::where('slug', $slug)->firstOrFail();
        $invoice = new Invoice([
            'account_id' => $account->id, 'invoice_number' => 'INV-'.uniqid(), 'plan_key' => $slug, 'plan_label' => $plan->label,
            'amount' => $plan->price, 'tax_amount' => 0, 'total_amount' => $plan->price, 'currency' => 'INR', 'payment_gateway' => 'manual', 'status' => 'pending',
        ]);
        $invoice->capturePlanTerms($plan)->save();
        app(InvoiceCreditService::class)->markPaidAndCreditQuota($invoice->id, 'pay_'.uniqid());
        if ($metaConnected) {
            WhatsAppSession::create(['account_id' => $account->id, 'status' => 'connected', 'meta_waba_id' => 'WABA1', 'meta_phone_number_id' => 'PN'.$account->id, 'meta_access_token' => 'EAAG-test']);
        }
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('admin');

        return $user;
    }

    private function draft(User $user, array $overrides = []): int
    {
        return $this->actingAs($user)->postJson(self::URL, $overrides + [
            'name' => 'Lead form', 'categories' => ['LEAD_GENERATION'], 'flow_json' => MetaFlowJson::blank(),
        ])->assertCreated()->json('data.id');
    }

    public function test_only_meta_plans_get_whatsapp_flows(): void
    {
        $this->actingAs($this->adminOn('starter'))->getJson(self::URL)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->adminOn('meta_growth'))->getJson(self::URL)->assertOk()->assertJsonPath('meta_connected', true);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->adminOn('meta_pro'))->getJson(self::URL)->assertOk();
    }

    public function test_a_draft_is_checked_locally_before_it_can_go_to_meta(): void
    {
        $user = $this->adminOn('meta_growth');
        $ok = $this->draft($user);
        $this->actingAs($user)->getJson(self::URL."/{$ok}")->assertOk()->assertJsonPath('data.local_errors', [])->assertJsonPath('data.first_screen', 'DETAILS');

        $bad = MetaFlowJson::blank();
        $bad['screens'][0]['terminal'] = false;
        $id = $this->draft($user, ['name' => 'Broken', 'flow_json' => $bad]);
        $this->actingAs($user)->getJson(self::URL."/{$id}")->assertJsonPath('data.local_errors.0', 'Mark the last screen as "terminal": true.');

        Http::fake();
        $this->actingAs($user)->postJson(self::URL."/{$id}/sync")->assertStatus(422);
        Http::assertNothingSent();

        $this->actingAs($user)->postJson(self::URL, ['name' => 'Lead form', 'categories' => ['OTHER'], 'flow_json' => MetaFlowJson::blank()])
            ->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_send_to_meta_publish_preview_and_published_flows_are_read_only(): void
    {
        $user = $this->adminOn('meta_pro');
        $id = $this->draft($user);

        Http::fake([
            'graph.facebook.com/v27.0/WABA1/flows' => Http::response(['id' => '9001'], 200),
            'graph.facebook.com/v27.0/9001/assets' => Http::response(['success' => true, 'validation_errors' => []], 200),
            'graph.facebook.com/v27.0/9001/publish' => Http::response(['success' => true], 200),
            'graph.facebook.com/v27.0/9001?*' => Http::response(['id' => '9001', 'preview' => ['preview_url' => 'https://business.facebook.com/wa/manage/flows/9001/preview', 'expires_at' => '2026-11-18T00:00:00+0000']], 200),
            'graph.facebook.com/v27.0/9001/deprecate' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($user)->postJson(self::URL."/{$id}/sync")->assertOk()->assertJsonPath('data.meta_flow_id', '9001')->assertJsonPath('data.meta_validation_errors', []);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/WABA1/flows') && $r['name'] === 'Lead form' && $r['categories'] === ['LEAD_GENERATION'] && $r->hasHeader('Authorization', 'Bearer EAAG-test'));
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/9001/assets') && str_contains($r->body(), 'FLOW_JSON') && str_contains($r->body(), '"DETAILS"'));
        // Meta needs objects, not lists: an empty screen "data" stays {} after PHP's round trip.
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/9001/assets') && str_contains($r->body(), '"data": {}') && ! str_contains($r->body(), '"data": []'));

        $this->actingAs($user)->postJson(self::URL."/{$id}/publish")->assertOk()->assertJsonPath('data.status', 'published');
        $this->actingAs($user)->getJson(self::URL."/{$id}/preview")->assertOk()->assertJsonPath('data.url', 'https://business.facebook.com/wa/manage/flows/9001/preview');

        // Published: read-only; a copy is an editable draft.
        $this->actingAs($user)->putJson(self::URL."/{$id}", ['name' => 'Changed', 'categories' => ['OTHER'], 'flow_json' => MetaFlowJson::blank()])
            ->assertStatus(422)->assertJsonPath('error_code', 'FLOW_NOT_EDITABLE');
        $copy = $this->actingAs($user)->postJson(self::URL."/{$id}/clone")->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');
        $this->assertSame('Lead form copy', $copy['name']);
        $this->assertNull($copy['meta_flow_id']);

        // Removing a published flow deprecates it on Meta.
        $this->actingAs($user)->deleteJson(self::URL."/{$id}")->assertOk();
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/9001/deprecate'));
        $this->assertNull(MetaFlow::find($id));
    }

    public function test_meta_validation_errors_block_publishing(): void
    {
        $user = $this->adminOn('meta_growth');
        $id = $this->draft($user);
        Http::fake([
            'graph.facebook.com/v27.0/WABA1/flows' => Http::response(['id' => '9002'], 200),
            'graph.facebook.com/v27.0/9002/assets' => Http::response(['success' => true, 'validation_errors' => [
                ['error' => 'INVALID_PROPERTY', 'error_type' => 'FLOW_JSON_ERROR', 'message' => 'Property "foo" is not allowed.', 'line_start' => 12],
            ]], 200),
        ]);

        $this->actingAs($user)->postJson(self::URL."/{$id}/sync")->assertOk()
            ->assertJsonPath('data.meta_validation_errors.0', 'FLOW_JSON_ERROR: Property "foo" is not allowed. (line 12)');
        $this->actingAs($user)->postJson(self::URL."/{$id}/publish")->assertStatus(422)->assertJsonPath('error_code', 'META_FLOW_FAILED');
    }

    public function test_without_a_meta_connection_meta_is_never_called(): void
    {
        $user = $this->adminOn('meta_growth', metaConnected: false);
        $id = $this->draft($user);
        Http::fake();

        $this->actingAs($user)->postJson(self::URL."/{$id}/sync")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'WhatsApp Setup'));
        Http::assertNothingSent();
    }

    public function test_ai_writes_the_flow_json_from_a_description(): void
    {
        $user = $this->adminOn('meta_growth');
        app(CreditService::class)->grant($user->account->fresh(), 100, 'test:grant:'.uniqid());
        Http::fake(fn () => Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => json_encode([
                'name' => 'Support ticket', 'category' => 'CUSTOMER_SUPPORT', 'flow_json' => MetaFlowJson::blank(),
            ])], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 400],
        ], 200));

        $this->actingAs($user)->postJson(self::URL.'/ai-generate', ['description' => 'A support ticket form: name, email, order id and the issue.'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Support ticket')
            ->assertJsonPath('data.category', 'CUSTOMER_SUPPORT')
            ->assertJsonPath('data.errors', [])
            ->assertJsonPath('data.flow_json.screens.0.id', 'DETAILS');
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->body(), 'support ticket form'));
    }

    public function test_the_local_check_catches_the_common_mistakes(): void
    {
        $json = MetaFlowJson::blank();
        $json['screens'][] = $json['screens'][0];
        $json['screens'][0]['layout']['children'][0]['children'][2]['on-click-action'] = ['name' => 'navigate', 'next' => ['type' => 'screen', 'name' => 'NOWHERE']];
        $json['routing_model'] = [];

        $errors = MetaFlowJson::check($json)['errors'];
        $this->assertContains('DETAILS: two screens have this id.', $errors);
        $this->assertContains('DETAILS: a button goes to "NOWHERE", which is not a screen of this flow.', $errors);
        $this->assertTrue(collect($errors)->contains(fn ($e) => str_contains($e, 'data endpoint')));
        $this->assertSame(['The flow is not valid JSON.'], MetaFlowJson::check('nope')['errors']);
    }
}
