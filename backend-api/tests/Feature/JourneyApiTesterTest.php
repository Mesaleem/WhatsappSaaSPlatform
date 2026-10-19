<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\InvoiceCreditService;
use App\Support\Security\HostResolver;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeHostResolver;
use Tests\TestCase;

/**
 * The journey builder's live API tester (owner request 2026-10-18): a request built in the UI is
 * sent from the server and its real response comes back -- only to public addresses.
 */
class JourneyApiTesterTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/whatsapp/api-connections/test';

    private FakeHostResolver $dns;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        $this->dns = new FakeHostResolver();
        $this->app->instance(HostResolver::class, $this->dns);
    }

    private function journeyUser(string $slug = 'meta_growth'): User
    {
        $account = Account::factory()->create(['account_type' => 'client']);
        $plan = Plan::where('slug', $slug)->firstOrFail();
        $invoice = new Invoice([
            'account_id' => $account->id, 'invoice_number' => 'INV-'.uniqid(), 'plan_key' => $slug, 'plan_label' => $plan->label,
            'amount' => $plan->price, 'tax_amount' => 0, 'total_amount' => $plan->price, 'currency' => 'INR', 'payment_gateway' => 'manual', 'status' => 'pending',
        ]);
        $invoice->capturePlanTerms($plan)->save();
        app(InvoiceCreditService::class)->markPaidAndCreditQuota($invoice->id, 'pay_'.uniqid());
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('admin');

        return $user;
    }

    public function test_send_returns_the_real_response_with_auth_query_and_body(): void
    {
        Http::fake(['api.example.com/*' => Http::response(['id' => 7, 'ok' => true], 201, ['Content-Type' => 'application/json', 'X-Trace' => 'abc'])]);

        $res = $this->actingAs($this->journeyUser())->postJson(self::URL, [
            'method' => 'POST',
            'url' => 'https://api.example.com/orders',
            'query' => [['key' => 'lang', 'value' => 'en']],
            'headers' => [['key' => 'X-Client', 'value' => 'waphub']],
            'auth' => ['type' => 'bearer', 'token' => 'tok-123'],
            'body' => '{"phone":"919876543210"}',
            'body_type' => 'json',
        ])->assertOk();

        $res->assertJsonPath('data.status', 201)->assertJsonPath('data.ok', true)->assertJsonPath('data.json.id', 7)->assertJsonPath('data.headers.X-Trace', 'abc');
        $this->assertGreaterThan(0, $res->json('data.size_bytes'));
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === 'https://api.example.com/orders?lang=en'
            && $r->hasHeader('Authorization', 'Bearer tok-123') && $r->hasHeader('X-Client', 'waphub') && $r->body() === '{"phone":"919876543210"}');
    }

    public function test_api_key_auth_can_go_in_the_query(): void
    {
        Http::fake(['api.example.com/*' => Http::response('pong', 200, ['Content-Type' => 'text/plain'])]);

        $this->actingAs($this->journeyUser())->postJson(self::URL, [
            'method' => 'GET', 'url' => 'https://api.example.com/ping', 'auth' => ['type' => 'api_key', 'key_name' => 'key', 'key_value' => 'k1', 'in' => 'query'],
        ])->assertOk()->assertJsonPath('data.body', 'pong')->assertJsonPath('data.json', null);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.example.com/ping?key=k1');
    }

    public function test_internal_addresses_are_refused_and_nothing_is_sent(): void
    {
        Http::fake();
        $this->dns->map['internal.example.com'] = ['10.0.0.5'];
        $user = $this->journeyUser();

        $this->actingAs($user)->postJson(self::URL, ['method' => 'GET', 'url' => 'http://127.0.0.1/admin'])->assertStatus(422)->assertJsonPath('error_code', 'UNSAFE_URL');
        $this->actingAs($user)->postJson(self::URL, ['method' => 'GET', 'url' => 'https://internal.example.com/'])->assertStatus(422)->assertJsonPath('error_code', 'UNSAFE_URL');
        $this->actingAs($user)->postJson(self::URL, ['method' => 'GET', 'url' => 'ftp://example.com/'])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_a_body_that_is_not_json_is_refused_before_sending(): void
    {
        Http::fake();
        $this->actingAs($this->journeyUser())->postJson(self::URL, ['method' => 'POST', 'url' => 'https://api.example.com/x', 'body' => '{bad', 'body_type' => 'json'])
            ->assertStatus(422)->assertJsonValidationErrors('body');
        Http::assertNothingSent();
    }

    public function test_only_plans_with_the_journey_builder_can_use_it(): void
    {
        $this->actingAs($this->journeyUser('starter'))->postJson(self::URL, ['method' => 'GET', 'url' => 'https://api.example.com/'])->assertForbidden();
    }
}
