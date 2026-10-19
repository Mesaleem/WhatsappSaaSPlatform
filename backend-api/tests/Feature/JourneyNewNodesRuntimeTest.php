<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\Capability;
use App\Models\CrmDocument;
use App\Models\CrmGatewaySetting;
use App\Models\Invoice;
use App\Models\JourneyApiConnection;
use App\Models\MailLog;
use App\Models\MailSetting;
use App\Models\MessageDispatchLog;
use App\Models\WaConversation;
use App\Models\WhatsAppFlow;
use App\Models\WhatsAppFlowSession;
use App\Models\WhatsAppSession;
use App\Services\Ai\AiManager;
use App\Services\Ai\Contracts\AiProvider;
use App\Services\Ai\Data\AiRequest;
use App\Services\Ai\Data\AiResponse;
use App\Services\Billing\InvoiceCreditService;
use App\Services\Chatbot\ChatbotEngineService;
use App\Services\Credits\CreditService;
use App\Services\WhatsApp\JourneyApiNodeRunner;
use App\Services\WhatsApp\JourneyAiNodeRunner;
use App\Services\WhatsApp\WhatsAppInbox;
use App\Services\WhatsApp\WhatsAppJourneyEngine;
use App\Support\JourneySecrets;
use App\Support\PlanCatalog;
use App\Support\Security\HostResolver;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeHostResolver;
use Tests\TestCase;

/**
 * 2026-10-19 — the last 11 palette nodes, run through the real inbound path and the real journeys
 * worker (resumeDueSession): API Request, Human Handover, External URL, Location, Request
 * Location / Address, Sticker, Email, Sub-journey, Payment and Classifier. Every outbound HTTP
 * call (WhatsApp engines, the API node's endpoints) is faked at the Http boundary.
 */
class JourneyNewNodesRuntimeTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '919812345678';

    /** @var list<array{url: string, method: string, headers: array<string, mixed>, body: string, data: array<string, mixed>}> */
    private array $calls = [];

    /** url fragment => [status, body] (or 'timeout') for the API node's endpoints */
    private array $api = [];

    private string $aiText = '2';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        $this->app->instance(HostResolver::class, new FakeHostResolver());

        Http::fake(function (HttpRequest $request) {
            $this->calls[] = ['url' => $request->url(), 'method' => $request->method(), 'headers' => $request->headers(), 'body' => $request->body(), 'data' => $request->data()];

            foreach ($this->api as $fragment => $answer) {
                if (str_contains($request->url(), $fragment)) {
                    if ($answer === 'timeout') {
                        throw new ConnectionException('timed out');
                    }

                    return Http::response($answer[1], $answer[0], ['Content-Type' => 'application/json']);
                }
            }

            if (str_contains($request->url(), 'graph.facebook.com')) {
                return Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]], 200);
            }

            return Http::response(['success' => true, 'message_id' => 'QR_'.uniqid()], 200);
        });
    }

    // ------------------------------------------------------------------ fixtures

    private function account(string $plan = 'growth', array $capabilities = []): Account
    {
        $account = Account::factory()->create();
        $p = PlanCatalog::find($plan);
        $invoice = Invoice::create([
            'account_id' => $account->id, 'invoice_number' => 'INV-'.uniqid(), 'plan_key' => $plan,
            'plan_label' => $p['label'], 'amount' => $p['price'], 'tax_amount' => 0,
            'total_amount' => $p['price'], 'currency' => 'INR', 'payment_gateway' => 'razorpay',
            'gateway_order_id' => 'order_'.uniqid(), 'status' => 'pending',
        ]);
        app(InvoiceCreditService::class)->markPaidAndCreditQuota($invoice->id, 'pay_'.uniqid());
        WhatsAppSession::create(['account_id' => $account->id, 'status' => 'connected'] + ($p['engine_type'] === 'meta' ? [
            'meta_phone_number_id' => '1098'.random_int(100000000, 999999999),
            'meta_waba_id' => '123456789012345',
            'meta_access_token' => 'EAAG_journey_new_nodes_token_0123456789',
        ] : []));

        foreach ($capabilities as $slug) {
            AccountEntitlement::updateOrCreate(
                ['account_id' => $account->id, 'capability_id' => Capability::where('slug', $slug)->value('id')],
                ['source' => 'manual_grant', 'granted_by_account_id' => null, 'revoked_at' => null],
            );
        }

        return $account->fresh();
    }

    private function text(string $id, string $text): array
    {
        return ['id' => $id, 'type' => 'text', 'data' => ['text' => $text]];
    }

    /** A chain t → nodes[0] → nodes[1] … ; extra edges as [source, target, handle]. */
    private function flow(Account $account, array $nodes, string $keyword = 'go', ?array $edges = null): WhatsAppFlow
    {
        $all = [['id' => 'e_t', 'source' => 't', 'target' => $nodes[0]['id']]];
        if ($edges === null) {
            for ($i = 1; $i < count($nodes); $i++) {
                $all[] = ['id' => "e{$i}", 'source' => $nodes[$i - 1]['id'], 'target' => $nodes[$i]['id']];
            }
        } else {
            foreach ($edges as $i => [$source, $target, $handle]) {
                $all[] = ['id' => "x{$i}", 'source' => $source, 'target' => $target, 'sourceHandle' => $handle];
            }
        }

        return WhatsAppFlow::create([
            'account_id' => $account->id, 'name' => 'New nodes '.$keyword, 'trigger_type' => 'keyword', 'trigger_value' => $keyword, 'is_active' => true,
            'graph_data' => ['nodes' => [['id' => 't', 'type' => 'trigger', 'data' => []], ...$nodes], 'edges' => $all],
        ]);
    }

    private function inbound(Account $account, string $text, string $engine = 'qr'): void
    {
        app(ChatbotEngineService::class)->handleInboundMessage($account->id, self::PHONE, $text, null, $engine, 'msg:'.uniqid());
    }

    private function flowSession(Account $account): WhatsAppFlowSession
    {
        return WhatsAppFlowSession::where('account_id', $account->id)->where('phone_number', self::PHONE)->latest('id')->firstOrFail();
    }

    private function runWorker(Account $account): string
    {
        return app(WhatsAppJourneyEngine::class)->resumeDueSession($this->flowSession($account)->id);
    }

    /** @return list<string> */
    private function sent(Account $account): array
    {
        return MessageDispatchLog::where('account_id', $account->id)->where('source', 'journey')->where('status', 'sent')->orderBy('id')->pluck('message_preview')->all();
    }

    /** @return list<array<string, mixed>> */
    private function callsTo(string $fragment): array
    {
        return array_values(array_filter($this->calls, fn ($c) => str_contains($c['url'], $fragment)));
    }

    // ================================================================== API Request

    public function test_api_get_runs_on_the_worker_with_secrets_decrypted_and_maps_the_answer(): void
    {
        $account = $this->account('growth', ['external_api']);
        $this->api['api.example.com/users'] = [200, ['data' => ['name' => 'Asha', 'tags' => ['vip']]]];
        $flow = $this->flow($account, [
            ['id' => 'x', 'type' => 'api', 'data' => [
                'method' => 'GET', 'url' => 'https://api.example.com/users/{{var_system.userChatId}}',
                'headers' => [['key' => 'Authorization', 'value' => 'Bearer s3cr3t-token']],
                'query' => [['key' => 'lang', 'value' => 'en']],
                'responseMapping' => [['key' => 'user_name', 'value' => 'data.name'], ['key' => 'first_tag', 'value' => 'data.tags[0]']],
                'outputVariable' => 'api_body',
            ]],
            $this->text('a', 'Hello {{user_name}} ({{first_tag}}, {{api_status}})'),
        ]);

        // The secret is stored encrypted, never in plaintext.
        $this->assertStringNotContainsString('s3cr3t-token', json_encode($flow->fresh()->graph_data));

        $this->inbound($account, 'go');
        $this->assertSame([WhatsAppFlowSession::STATUS_WAITING, 'x'], [$this->flowSession($account)->status, $this->flowSession($account)->current_node_id]);
        $this->assertSame([], $this->callsTo('api.example.com'), 'no outbound call inside the inbound request');

        $this->assertSame(WhatsAppFlowSession::STATUS_COMPLETED, $this->runWorker($account));

        $call = $this->callsTo('api.example.com')[0];
        $this->assertSame('https://api.example.com/users/'.self::PHONE.'?lang=en', $call['url']);
        $this->assertSame(['Bearer s3cr3t-token'], $call['headers']['Authorization']);
        $this->assertSame(['Hello Asha (vip, 200)'], $this->sent($account));
        $this->assertSame(['data' => ['name' => 'Asha', 'tags' => ['vip']]], $this->flowSession($account)->context_data['api_body']);
        $this->assertStringNotContainsString('s3cr3t-token', json_encode($this->flowSession($account)->context_data));
    }

    public function test_api_node_uses_its_saved_connection_base_url_and_secret_headers(): void
    {
        $account = $this->account('growth', ['external_api']);
        $connection = JourneyApiConnection::create([
            'account_id' => $account->id, 'name' => 'Orders API', 'base_url' => 'https://api.example.com/v1/',
            'headers' => [['key' => 'X-Api-Key', 'value' => JourneySecrets::PREFIX.Crypt::encryptString('conn-key-9')], ['key' => 'Accept', 'value' => 'application/json']],
            'query' => [],
        ]);
        $this->api['api.example.com/v1/orders'] = [201, ['order' => ['id' => 'A-77']]];
        $this->flow($account, [
            ['id' => 'x', 'type' => 'api', 'data' => [
                'apiConnectionId' => $connection->id, 'method' => 'POST', 'url' => '/orders',
                'body' => '{"phone": "{{var_system.userChatId}}", "qty": 2}',
                'responseMapping' => [['key' => 'order_id', 'value' => 'order.id']],
            ]],
            $this->text('a', 'Order {{order_id}} placed'),
        ]);

        $this->inbound($account, 'go');
        $this->runWorker($account);

        $call = $this->callsTo('api.example.com')[0];
        $this->assertSame(['POST', 'https://api.example.com/v1/orders'], [$call['method'], $call['url']]);
        $this->assertSame(['conn-key-9'], $call['headers']['X-Api-Key']);
        $this->assertSame(['phone' => self::PHONE, 'qty' => 2], json_decode($call['body'], true));
        $this->assertSame(['Order A-77 placed'], $this->sent($account));
    }

    public function test_a_get_without_an_answer_is_retried_but_a_post_continues_with_its_status(): void
    {
        $account = $this->account('growth', ['external_api']);
        $this->api['api.example.com/slow'] = 'timeout';
        $this->flow($account, [['id' => 'x', 'type' => 'api', 'data' => ['method' => 'GET', 'url' => 'https://api.example.com/slow']], $this->text('a', 'never yet')]);

        $this->inbound($account, 'go');
        $this->runWorker($account);
        $session = $this->flowSession($account);
        $this->assertSame([WhatsAppFlowSession::STATUS_WAITING, 'x'], [$session->status, $session->current_node_id]);
        $this->assertStringContainsString('retried', (string) $session->last_error);
        $this->assertSame([], $this->sent($account));

        $other = $this->account('growth', ['external_api']);
        $this->api['api.example.com/broken'] = [500, ['error' => 'boom']];
        $this->flow($other, [['id' => 'x', 'type' => 'api', 'data' => ['method' => 'POST', 'url' => 'https://api.example.com/broken']], $this->text('a', 'status {{api_status}}')], 'go');
        $this->inbound($other, 'go');
        $this->runWorker($other);
        $this->assertSame(['status 500'], $this->sent($other));
    }

    public function test_a_private_address_fails_the_api_node_permanently(): void
    {
        $account = $this->account('growth', ['external_api']);
        $this->flow($account, [['id' => 'x', 'type' => 'api', 'data' => ['method' => 'GET', 'url' => 'http://127.0.0.1/admin']], $this->text('a', 'never')]);

        $this->inbound($account, 'go');
        $this->runWorker($account);

        $session = $this->flowSession($account);
        $this->assertSame(WhatsAppFlowSession::STATUS_FAILED, $session->status);
        $this->assertStringContainsString('only public internet addresses', (string) $session->last_error);
        $this->assertSame([], $this->callsTo('127.0.0.1'));
    }

    public function test_pluck_reads_dotted_and_indexed_paths(): void
    {
        $json = ['data' => ['items' => [['name' => 'A'], ['name' => 'B']]]];
        $this->assertSame('B', JourneyApiNodeRunner::pluck($json, 'data.items[1].name'));
        $this->assertSame('A', JourneyApiNodeRunner::pluck($json, '$.data.items.0.name'));
        $this->assertNull(JourneyApiNodeRunner::pluck($json, 'data.missing.x'));
        $this->assertSame($json, JourneyApiNodeRunner::pluck($json, '$'));
    }

    // ================================================================== send nodes (Meta)

    public function test_sticker_location_and_external_url_send_their_cloud_api_messages(): void
    {
        $account = $this->account('business');
        $this->flow($account, [
            ['id' => 's', 'type' => 'sticker', 'data' => ['mediaUrl' => 'https://cdn.example.com/hi.webp', 'caption' => 'ignored']],
            ['id' => 'l', 'type' => 'location', 'data' => ['latitude' => 19.076, 'longitude' => 72.8777, 'name' => 'Head office', 'address' => 'Mumbai']],
            ['id' => 'u', 'type' => 'external_url', 'data' => ['body' => 'Track it here', 'buttonText' => 'Track order', 'url' => 'https://shop.example.com/t/{{var_system.userChatId}}']],
        ]);

        $this->inbound($account, 'go', 'meta');

        $graph = array_map(fn ($c) => $c['data'], $this->callsTo('graph.facebook.com'));
        $this->assertSame(['type' => 'sticker', 'sticker' => ['link' => 'https://cdn.example.com/hi.webp']], array_intersect_key($graph[0], ['type' => 1, 'sticker' => 1]));
        $this->assertSame(['latitude' => 19.076, 'longitude' => 72.8777, 'name' => 'Head office', 'address' => 'Mumbai'], $graph[1]['location']);
        $this->assertSame('cta_url', $graph[2]['interactive']['type']);
        $this->assertSame(['display_text' => 'Track order', 'url' => 'https://shop.example.com/t/'.self::PHONE], $graph[2]['interactive']['action']['parameters']);
        $this->assertSame(WhatsAppFlowSession::STATUS_COMPLETED, $this->flowSession($account)->status);
    }

    public function test_request_location_waits_for_the_shared_location_and_stores_it(): void
    {
        $account = $this->account('business');
        $this->flow($account, [
            ['id' => 'r', 'type' => 'location_request', 'data' => ['body' => 'Please share your location']],
            $this->text('a', 'Got {{location}} ({{location_name}})'),
        ]);

        $this->inbound($account, 'go', 'meta');
        $request = $this->callsTo('graph.facebook.com')[0]['data'];
        $this->assertSame(['type' => 'location_request_message', 'body' => ['text' => 'Please share your location'], 'action' => ['name' => 'send_location']], $request['interactive']);
        $this->assertTrue(app(WhatsAppJourneyEngine::class)->awaitsRichReply($account->id, self::PHONE));

        $this->inbound($account, '[Location] {"latitude":12.97,"longitude":77.59,"name":"Home"}', 'meta');

        $this->assertSame(['Please share your location', 'Got 12.97,77.59 (Home)'], $this->sent($account));
        $this->assertSame(WhatsAppFlowSession::STATUS_COMPLETED, $this->flowSession($account)->status);
    }

    public function test_request_address_stores_each_field_and_a_one_line_address(): void
    {
        $account = $this->account('business');
        $this->flow($account, [
            ['id' => 'r', 'type' => 'address_request', 'data' => ['body' => 'Where should we deliver?']],
            $this->text('a', 'Delivering to {{address}} — PIN {{address_in_pin_code}}'),
        ]);

        $this->inbound($account, 'go', 'meta');
        $this->assertSame('address_message', $this->callsTo('graph.facebook.com')[0]['data']['interactive']['type']);
        $this->assertSame(['country' => 'IN'], $this->callsTo('graph.facebook.com')[0]['data']['interactive']['action']['parameters']);

        $this->inbound($account, '[Address] {"name":"Asha","house_number":"12","address":"MG Road","city":"Pune","in_pin_code":"411001"}', 'meta');

        $this->assertSame('Delivering to 12, MG Road, Pune, 411001 — PIN 411001', $this->sent($account)[1]);
    }

    // ================================================================== Human Handover

    public function test_human_handover_sends_its_message_and_pauses_the_bot_until_resolved(): void
    {
        $account = $this->account('growth', ['crm']);
        $this->flow($account, [['id' => 'h', 'type' => 'human_intervention', 'data' => ['message' => 'Connecting you to our team…', 'queueId' => 'billing']], $this->text('never', 'not reached')]);

        $this->inbound($account, 'go');

        $this->assertSame(['Connecting you to our team…'], $this->sent($account));
        $this->assertSame(WhatsAppFlowSession::STATUS_COMPLETED, $this->flowSession($account)->status);
        $conversation = WaConversation::where('account_id', $account->id)->where('contact_phone', self::PHONE)->firstOrFail();
        $this->assertTrue($conversation->withAgent());
        $this->assertSame('billing', $conversation->handover_note);

        // While a person handles it, a new message starts nothing.
        $this->inbound($account, 'go');
        $this->assertSame(1, WhatsAppFlowSession::where('account_id', $account->id)->count());

        // Resolved: the bot answers again.
        $conversation->forceFill(['handover_at' => null])->save();
        $this->assertFalse(app(WhatsAppInbox::class)->isWithAgent($account->id, self::PHONE));
        $this->inbound($account, 'go');
        $this->assertSame(2, WhatsAppFlowSession::where('account_id', $account->id)->count());
    }

    // ================================================================== Email

    public function test_email_node_sends_through_the_platform_mailer_and_logs_it(): void
    {
        MailSetting::create(['mailer' => 'array', 'host' => 'smtp.example.test', 'port' => 587, 'from_address' => 'no-reply@example.test', 'from_name' => 'WapHub']);
        $account = $this->account('growth', ['email']);
        $this->flow($account, [
            ['id' => 'q', 'type' => 'question', 'data' => ['prompt_text' => 'Your name?', 'variable_name' => 'customer_name', 'input_type' => 'text']],
            ['id' => 'm', 'type' => 'email', 'data' => ['to' => 'sales@example.test', 'subject' => 'New lead: {{customer_name}}', 'body' => "Name: {{customer_name}}\nPhone: {{var_system.userChatId}}"]],
            $this->text('a', 'Thanks!'),
        ]);

        $this->inbound($account, 'go');
        $this->inbound($account, 'Asha <b>');
        $this->assertSame([], MailLog::where('template_slug', 'journey_email')->pluck('id')->all(), 'mail goes out on the worker');
        $this->runWorker($account);

        $messages = Mail::mailer('account_mail')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $this->assertSame('New lead: Asha <b>', $email->getSubject());
        $this->assertStringContainsString('Asha &lt;b&gt;', $email->getHtmlBody());
        $this->assertStringContainsString(self::PHONE, $email->getHtmlBody());
        $this->assertSame(['sales@example.test'], MailLog::where('template_slug', 'journey_email')->pluck('recipient_email')->all());
        $this->assertSame(['Your name?', 'Thanks!'], $this->sent($account));
    }

    public function test_email_node_fails_clearly_when_mail_is_not_set_up(): void
    {
        $account = $this->account('growth', ['email']);
        $this->flow($account, [['id' => 'm', 'type' => 'email', 'data' => ['to' => 'ops@example.test', 'subject' => 'S', 'body' => 'B']]]);

        $this->inbound($account, 'go');
        $this->runWorker($account);

        $this->assertSame(WhatsAppFlowSession::STATUS_FAILED, $this->flowSession($account)->status);
        $this->assertStringContainsString('Mail Settings', (string) $this->flowSession($account)->last_error);
    }

    // ================================================================== Sub-journey

    public function test_sub_journey_runs_the_other_journey_then_returns_with_its_variables(): void
    {
        $account = $this->account('growth');
        $child = $this->flow($account, [
            ['id' => 'cq', 'type' => 'question', 'data' => ['prompt_text' => 'Child asks: city?', 'variable_name' => 'city', 'input_type' => 'text']],
            $this->text('ct', 'Child done'),
        ], 'childonly');
        $this->flow($account, [
            $this->text('a', 'Parent start'),
            ['id' => 'j', 'type' => 'journey', 'data' => ['mode' => 'static', 'journeyId' => (string) $child->id]],
            $this->text('c', 'Back in parent: {{city}}'),
        ]);

        $this->inbound($account, 'go');
        $this->assertSame(['Parent start', 'Child asks: city?'], $this->sent($account));
        $this->assertSame((int) $child->id, (int) $this->flowSession($account)->flow_id);

        $this->inbound($account, 'Pune');

        $this->assertSame(['Parent start', 'Child asks: city?', 'Child done', 'Back in parent: Pune'], $this->sent($account));
        $this->assertSame(3, WhatsAppFlowSession::where('account_id', $account->id)->count(), 'parent, child, parent again');
        $this->assertSame(0, WhatsAppFlowSession::where('account_id', $account->id)->whereIn('status', WhatsAppFlowSession::OPEN_STATUSES)->count());
    }

    public function test_sub_journeys_calling_each_other_in_a_loop_are_stopped(): void
    {
        $account = $this->account('growth');
        $a = $this->flow($account, [$this->text('a', 'A')], 'go');
        $b = $this->flow($account, [$this->text('b', 'B'), ['id' => 'jb', 'type' => 'journey', 'data' => ['journeyId' => (string) $a->id]]], 'bonly');
        $a->forceFill(['graph_data' => ['nodes' => [['id' => 't', 'type' => 'trigger', 'data' => []], $this->text('a', 'A'), ['id' => 'ja', 'type' => 'journey', 'data' => ['journeyId' => (string) $b->id]]], 'edges' => [['id' => 'e1', 'source' => 't', 'target' => 'a'], ['id' => 'e2', 'source' => 'a', 'target' => 'ja']]]])->save();

        $this->inbound($account, 'go');

        $this->assertLessThanOrEqual(12, count($this->sent($account)));
        $this->assertSame(0, WhatsAppFlowSession::where('account_id', $account->id)->whereIn('status', WhatsAppFlowSession::OPEN_STATUSES)->count());
        $this->assertStringContainsString('loop', (string) WhatsAppFlowSession::where('account_id', $account->id)->where('status', WhatsAppFlowSession::STATUS_EXPIRED)->value('last_error'));
    }

    // ================================================================== Payment

    public function test_payment_issues_a_crm_invoice_and_sends_its_pay_link_once(): void
    {
        $account = $this->account('growth', ['payments']);
        CrmGatewaySetting::create(['account_id' => $account->id, 'gateway' => 'razorpay', 'mode' => 'test', 'key_id' => 'rzp_test_x', 'key_secret' => 'sec', 'webhook_token' => 'wt_'.uniqid(), 'is_enabled' => true]);
        $this->flow($account, [['id' => 'p', 'type' => 'payment', 'data' => ['amount' => 499, 'currency' => 'INR', 'description' => 'Consultation fee']], $this->text('a', 'Invoice {{payment_invoice_number}}')]);

        $this->inbound($account, 'go');
        $this->assertSame(0, CrmDocument::count(), 'created on the worker');
        $this->runWorker($account);

        $invoice = CrmDocument::sole();
        $this->assertSame([CrmDocument::TYPE_INVOICE, 'issued', '499.00'], [$invoice->type, $invoice->status, (string) $invoice->grand_total]);
        $sent = $this->sent($account);
        $this->assertStringContainsString('Consultation fee', $sent[0]);
        $this->assertStringContainsString('/d/'.$invoice->public_token, $sent[0]);
        $this->assertSame('Invoice '.$invoice->number, $sent[1]);
        $this->assertArrayNotHasKey('@payments', $this->flowSession($account)->context_data);
    }

    public function test_payment_without_an_online_gateway_fails_with_where_to_set_it_up(): void
    {
        $account = $this->account('growth', ['payments']);
        $this->flow($account, [['id' => 'p', 'type' => 'payment', 'data' => ['amount' => 100, 'currency' => 'INR']]]);

        $this->inbound($account, 'go');
        $this->runWorker($account);

        $this->assertSame(WhatsAppFlowSession::STATUS_FAILED, $this->flowSession($account)->status);
        $this->assertStringContainsString('Online payments', (string) $this->flowSession($account)->last_error);
        $this->assertSame(0, CrmDocument::count());
    }

    // ================================================================== Classifier

    public function test_classifier_follows_the_branch_the_ai_picks(): void
    {
        config([
            'ai.default' => 'fake', 'ai.enabled' => ['fake'], 'ai.providers.fake' => ['model' => 'fake-model'],
            'ai.credits.tokens_per_credit' => 1000, 'ai.credits.minimum_per_operation' => 1,
            'ai.credits.tokens_per_credit_overrides' => [], 'ai.credits.missing_usage' => 'minimum',
            'ai.journey.allowed_models' => [],
        ]);
        $test = $this;
        app(AiManager::class)->extend('fake', fn () => new class($test) implements AiProvider {
            public function __construct(private readonly JourneyNewNodesRuntimeTest $test) {}
            public function name(): string { return 'fake'; }
            public function generateText(AiRequest $request): AiResponse { return new AiResponse('fake', 'fake-model', $this->test->aiAnswer(), null, 100, 5, 'stop'); }
            public function generateStructured(AiRequest $request): AiResponse { return $this->generateText($request)->withData([]); }
        });

        $account = $this->account('growth', ['ai']);
        app(CreditService::class)->grant($account, 100, 'test:grant:'.uniqid());
        $this->flow($account, [
            ['id' => 'q', 'type' => 'question', 'data' => ['prompt_text' => 'How can we help?', 'variable_name' => 'msg', 'input_type' => 'text']],
            ['id' => 'c', 'type' => 'classifier', 'data' => ['inputVariable' => 'msg', 'outputVariable' => 'intent', 'branches' => [['label' => 'Sales'], ['label' => 'Support'], ['label' => 'Other']]]],
            $this->text('sales', 'Sales team'),
            $this->text('support', 'Support team ({{intent}})'),
        ], 'go', [['t', 'q', 'next'], ['q', 'c', 'next'], ['c', 'sales', 'branch_1'], ['c', 'support', 'branch_2']]);

        $this->inbound($account, 'go');
        $this->inbound($account, 'my order is broken');
        $this->runWorker($account);

        $this->assertSame(['How can we help?', 'Support team (Support)'], $this->sent($account));
    }

    public function test_branch_index_reads_a_number_or_a_label_else_none(): void
    {
        $labels = ['Sales', 'Support', 'Other'];
        $this->assertSame(1, JourneyAiNodeRunner::branchIndex('2', $labels));
        $this->assertSame(0, JourneyAiNodeRunner::branchIndex('Category: sales', $labels));
        $this->assertNull(JourneyAiNodeRunner::branchIndex('7', $labels));
        $this->assertNull(JourneyAiNodeRunner::branchIndex('no idea', $labels));
    }

    public function aiAnswer(): string
    {
        return $this->aiText;
    }
}
