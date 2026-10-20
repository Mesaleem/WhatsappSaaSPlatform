<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\SocialProviderConfig;
use App\Models\User;
use App\Models\WhatsAppSession;
use App\Services\Billing\InvoiceCreditService;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * "Connect with Facebook" with the platform's Meta app (owner request 2026-10-18): a client on a Meta
 * plan does not create a Facebook app -- it clicks Connect, and the Embedded Signup callback fills in
 * its phone number id, WhatsApp Business Account and token. A client's own app still wins when saved;
 * typing the details by hand still works.
 */
class MetaPlatformSignupTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/whatsapp/meta-config';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    private function metaAdmin(): User
    {
        $account = Account::factory()->create(['account_type' => 'client']);
        $plan = Plan::where('slug', 'meta_growth')->firstOrFail();
        $invoice = new Invoice([
            'account_id' => $account->id, 'invoice_number' => 'INV-'.uniqid(), 'plan_key' => 'meta_growth', 'plan_label' => $plan->label,
            'amount' => $plan->price, 'tax_amount' => 0, 'total_amount' => $plan->price, 'currency' => 'INR', 'payment_gateway' => 'manual', 'status' => 'pending',
        ]);
        $invoice->capturePlanTerms($plan)->save();
        app(InvoiceCreditService::class)->markPaidAndCreditQuota($invoice->id, 'pay_'.uniqid());
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('admin');

        return $user;
    }

    private function platformApp(): void
    {
        SocialProviderConfig::create(['provider' => 'meta', 'client_id' => '111222333', 'client_secret' => 'platform-secret', 'is_active' => true]);
        PlatformSetting::put('meta_whatsapp_signup_config_id', '999888777');
        // Embedded Signup is the mode after Meta's Tech Provider approval; the default is a Facebook
        // login (MetaLoginConnectTest, 2026-10-20).
        PlatformSetting::put('meta_whatsapp_signup_mode', 'embedded');
    }

    public function test_without_a_platform_app_connecting_is_not_offered(): void
    {
        $user = $this->metaAdmin();
        $this->actingAs($user)->getJson(self::BASE.'/app-credentials')->assertOk()->assertJsonPath('configured', false)->assertJsonPath('platform_app', false);
        $this->actingAs($user)->getJson(self::BASE.'/oauth/start')->assertStatus(422)->assertJsonPath('error_code', 'META_APP_NOT_CONFIGURED');
    }

    public function test_the_platform_app_lets_a_client_connect_and_the_callback_fills_everything_in(): void
    {
        $this->platformApp();
        $user = $this->metaAdmin();

        $this->actingAs($user)->getJson(self::BASE.'/app-credentials')->assertOk()
            ->assertJsonPath('configured', true)->assertJsonPath('own_app', false)->assertJsonPath('platform_app', true);
        $this->actingAs($user)->getJson(self::BASE.'/oauth/start')->assertOk()
            ->assertJsonPath('meta_app_id', '111222333')->assertJsonPath('meta_config_id', '999888777');

        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'EAAG-from-signup'], 200),
            '*/WABA77/subscribed_apps' => Http::response(['success' => true], 200),
            '*/PN77/register' => Http::response(['success' => true], 200),
            '*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($user)->postJson(self::BASE.'/oauth/exchange', ['code' => 'abc', 'waba_id' => 'WABA77', 'phone_number_id' => 'PN77'])
            ->assertCreated()->assertJsonPath('meta_phone_number_id', 'PN77')->assertJsonPath('meta_waba_id', 'WABA77');

        $session = WhatsAppSession::where('account_id', $user->account_id)->firstOrFail();
        $this->assertSame(['PN77', 'WABA77', 'EAAG-from-signup', 'connected'], [$session->meta_phone_number_id, $session->meta_waba_id, $session->meta_access_token, $session->status]);
        // The code was exchanged with the PLATFORM app's secret.
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'oauth/access_token') && str_contains($r->url(), 'client_id=111222333') && str_contains($r->url(), 'client_secret=platform-secret'));
    }

    public function test_a_clients_own_app_wins_over_the_platform_app(): void
    {
        $this->platformApp();
        $user = $this->metaAdmin();
        WhatsAppSession::create(['account_id' => $user->account_id, 'status' => 'disconnected', 'meta_app_id' => '555', 'meta_app_secret' => 'own-secret', 'meta_config_id' => '444']);

        $this->actingAs($user)->getJson(self::BASE.'/app-credentials')->assertJsonPath('own_app', true);
        $this->actingAs($user)->getJson(self::BASE.'/oauth/start')->assertOk()->assertJsonPath('meta_app_id', '555')->assertJsonPath('meta_config_id', '444');
    }

    public function test_only_the_super_admin_sets_the_platform_configuration_id(): void
    {
        SocialProviderConfig::create(['provider' => 'meta', 'client_id' => '111222333', 'client_secret' => 'platform-secret', 'is_active' => true]);
        $superAdmin = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $superAdmin->assignRole('super_admin');

        $this->actingAs($this->metaAdmin())->putJson('/api/admin/meta-whatsapp-signup', ['config_id' => '1'])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($superAdmin)->putJson('/api/admin/meta-whatsapp-signup', ['config_id' => 'abc'])->assertStatus(422);
        $this->actingAs($superAdmin)->putJson('/api/admin/meta-whatsapp-signup', ['config_id' => '999888777'])
            ->assertOk()->assertJsonPath('ready', true)->assertJsonPath('meta_app_id', '111222333');
    }
}
