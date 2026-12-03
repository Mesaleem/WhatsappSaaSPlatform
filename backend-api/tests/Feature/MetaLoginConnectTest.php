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
 * "Connect with Facebook" as a Facebook login (2026-10-20): before Meta approves the platform as a
 * Tech Provider, a Meta-plan client logs in with Facebook, picks one of the numbers of the WhatsApp
 * Business account it shared, and WapHub saves everything — no IDs typed.
 */
class MetaLoginConnectTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/whatsapp/meta-config';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        SocialProviderConfig::create(['provider' => 'meta', 'client_id' => '111222333', 'client_secret' => 'platform-secret', 'is_active' => true]);
    }

    private function metaAdmin(): User
    {
        $account = Account::factory()->create(['account_type' => 'client']);
        $plan = Plan::where('slug', 'meta_pro')->firstOrFail();
        $invoice = new Invoice([
            'account_id' => $account->id, 'invoice_number' => 'INV-'.uniqid(), 'plan_key' => 'meta_pro', 'plan_label' => $plan->label,
            'amount' => $plan->price, 'tax_amount' => 0, 'total_amount' => $plan->price, 'currency' => 'INR', 'payment_gateway' => 'manual', 'status' => 'pending',
        ]);
        $invoice->capturePlanTerms($plan)->save();
        app(InvoiceCreditService::class)->markPaidAndCreditQuota($invoice->id, 'pay_'.uniqid());
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('admin');

        return $user;
    }

    private function fakeMeta(array $wabaIds = ['5001'], string $appId = '111222333'): void
    {
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'EAAG-long-lived', 'expires_in' => 5183944]),
            '*/debug_token*' => Http::response(['data' => ['app_id' => $appId, 'is_valid' => true, 'granular_scopes' => [
                ['scope' => 'whatsapp_business_management', 'target_ids' => $wabaIds],
                ['scope' => 'whatsapp_business_messaging', 'target_ids' => $wabaIds],
            ]]]),
            '*/5001/phone_numbers*' => Http::response(['data' => [['id' => '7001', 'display_phone_number' => '+1 555 143 5658', 'verified_name' => 'Test Number']]]),
            '*/5001/subscribed_apps' => Http::response(['success' => true]),
            '*/7001?*' => Http::response(['verified_name' => 'Test Number', 'display_phone_number' => '+1 555 143 5658']),
            '*/5001?*' => Http::response(['id' => '5001', 'name' => 'WA Saas']),
        ]);
    }

    public function test_login_is_the_default_mode_and_needs_no_configuration_id(): void
    {
        $user = $this->metaAdmin();

        $this->actingAs($user)->getJson(self::BASE.'/app-credentials')->assertOk()
            ->assertJsonPath('configured', true)->assertJsonPath('mode', 'login');
        $this->actingAs($user)->getJson(self::BASE.'/oauth/start')->assertOk()
            ->assertJsonPath('mode', 'login')->assertJsonPath('meta_app_id', '111222333')
            ->assertJsonPath('scope', 'whatsapp_business_management,whatsapp_business_messaging')
            ->assertJsonMissingPath('meta_config_id');
    }

    public function test_a_facebook_login_for_business_configuration_is_handed_to_the_login(): void
    {
        $superAdmin = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $superAdmin->assignRole('super_admin');
        $user = $this->metaAdmin();

        $this->actingAs($superAdmin)->putJson('/api/admin/meta-whatsapp-signup', ['login_config_id' => 'x1'])->assertStatus(422);
        $this->actingAs($superAdmin)->putJson('/api/admin/meta-whatsapp-signup', ['login_config_id' => '4452764248304410'])
            ->assertOk()->assertJsonPath('login_config_id', '4452764248304410')->assertJsonPath('mode', 'login');
        $this->app['auth']->forgetGuards();

        $this->actingAs($user)->getJson(self::BASE.'/oauth/start')->assertOk()
            ->assertJsonPath('mode', 'login')->assertJsonPath('meta_config_id', '4452764248304410');

        // A client's own Meta app has no such configuration here: it keeps the plain scope login.
        WhatsAppSession::create(['account_id' => $user->account_id, 'status' => 'disconnected', 'meta_app_id' => '555', 'meta_app_secret' => 'own-secret', 'meta_config_id' => '444']);
        $this->actingAs($user)->getJson(self::BASE.'/oauth/start')->assertOk()
            ->assertJsonPath('meta_app_id', '555')->assertJsonMissingPath('meta_config_id');
    }

    public function test_a_client_logs_in_picks_a_number_and_everything_is_saved(): void
    {
        $user = $this->metaAdmin();
        $this->fakeMeta();

        $res = $this->actingAs($user)->postJson(self::BASE.'/oauth/login/accounts', ['access_token' => 'short-lived-from-browser'])->assertOk()
            ->assertJsonPath('accounts.0.waba_id', '5001')->assertJsonPath('accounts.0.name', 'WA Saas')
            ->assertJsonPath('accounts.0.numbers.0.phone_number_id', '7001');
        $this->assertStringNotContainsString('EAAG-long-lived', $res->getContent(), 'the token never goes back to the browser');

        $this->actingAs($user)->postJson(self::BASE.'/oauth/login/connect', ['nonce' => $res->json('nonce'), 'waba_id' => '5001', 'phone_number_id' => '7001'])
            ->assertCreated()->assertJsonPath('meta_phone_number_id', '7001');

        $session = WhatsAppSession::where('account_id', $user->account_id)->firstOrFail();
        $this->assertSame(['7001', '5001', 'EAAG-long-lived', 'connected'], [$session->meta_phone_number_id, $session->meta_waba_id, $session->meta_access_token, $session->status]);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'fb_exchange_token=short-lived-from-browser') && str_contains($r->url(), 'client_secret=platform-secret'));
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '5001/subscribed_apps'));

        // The nonce is single-use.
        $this->actingAs($user)->postJson(self::BASE.'/oauth/login/connect', ['nonce' => $res->json('nonce'), 'waba_id' => '5001', 'phone_number_id' => '7001'])
            ->assertStatus(422)->assertJsonPath('error_code', 'META_LOGIN_EXPIRED');
    }

    public function test_nothing_shared_and_a_token_of_another_app_are_refused(): void
    {
        $user = $this->metaAdmin();
        $this->fakeMeta([]);
        $this->actingAs($user)->postJson(self::BASE.'/oauth/login/accounts', ['access_token' => 'x'])
            ->assertStatus(422)->assertJsonPath('error_code', 'META_NO_WABA_SHARED');

        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakeMeta(['5001'], '999');
        $this->actingAs($user)->postJson(self::BASE.'/oauth/login/accounts', ['access_token' => 'x'])
            ->assertStatus(422)->assertJsonPath('error_code', 'META_NO_WABA_SHARED');
    }

    public function test_a_nonce_of_another_account_or_a_number_outside_the_account_is_refused(): void
    {
        $user = $this->metaAdmin();
        $other = $this->metaAdmin();
        $this->fakeMeta();
        $nonce = $this->actingAs($user)->postJson(self::BASE.'/oauth/login/accounts', ['access_token' => 'x'])->json('nonce');

        $this->app['auth']->forgetGuards();
        $this->actingAs($other)->postJson(self::BASE.'/oauth/login/connect', ['nonce' => $nonce, 'waba_id' => '5001', 'phone_number_id' => '7001'])
            ->assertStatus(422)->assertJsonPath('error_code', 'META_LOGIN_EXPIRED');

        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->postJson(self::BASE.'/oauth/login/connect', ['nonce' => $nonce, 'waba_id' => '5001', 'phone_number_id' => '7999'])->assertStatus(422);
        $this->actingAs($user)->postJson(self::BASE.'/oauth/login/connect', ['nonce' => $nonce, 'waba_id' => '6001', 'phone_number_id' => '7001'])->assertStatus(422);
        $this->assertNull(WhatsAppSession::where('account_id', $user->account_id)->value('meta_phone_number_id'));
    }

    public function test_the_super_admin_switches_to_embedded_signup_after_meta_approval(): void
    {
        $superAdmin = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $superAdmin->assignRole('super_admin');

        $this->actingAs($superAdmin)->getJson('/api/admin/meta-whatsapp-signup')->assertOk()->assertJsonPath('mode', 'login')->assertJsonPath('ready', true);
        $this->actingAs($superAdmin)->putJson('/api/admin/meta-whatsapp-signup', ['mode' => 'other'])->assertStatus(422);
        $this->actingAs($superAdmin)->putJson('/api/admin/meta-whatsapp-signup', ['mode' => 'embedded'])
            ->assertOk()->assertJsonPath('mode', 'embedded')->assertJsonPath('ready', false); // no configuration ID yet
        $this->assertSame('embedded', PlatformSetting::get('meta_whatsapp_signup_mode'));
    }
}
