<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\PaymentGatewaySetting;
use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * PhonePe Payment Gateway (owner request 2026-10-20): configured by the Super Admin next to Razorpay and
 * Stripe; a client pays an invoice on PhonePe's hosted page, comes back, and the invoice is paid only
 * once PhonePe's status API (or its signed webhook) confirms the full amount.
 */
class PhonePeGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $user->assignRole('super_admin');

        return $user;
    }

    private function configure(): void
    {
        PaymentGatewaySetting::create([
            'gateway' => 'phonepe', 'mode' => 'test', 'is_enabled' => true,
            'test_key_id' => 'TESTCLIENT', 'test_key_secret' => 'test-secret', 'test_client_version' => '1',
            'test_webhook_username' => 'waphub', 'test_webhook_secret' => 'hook-pass',
        ]);
    }

    private function fakePhonePe(string $state = 'COMPLETED', ?int $amount = null): void
    {
        Http::fake([
            '*/v1/oauth/token' => Http::response(['access_token' => 'O-TOKEN', 'expires_at' => time() + 3600, 'token_type' => 'O-Bearer']),
            '*/checkout/v2/pay' => Http::response(['orderId' => 'OMO123', 'state' => 'PENDING', 'redirectUrl' => 'https://mercury-uat.phonepe.com/transact/abc']),
            '*/checkout/v2/order/*/status*' => fn (HttpRequest $r) => Http::response(['state' => $state, 'amount' => $amount ?? 0, 'orderId' => 'OMO123']),
        ]);
    }

    private function clientWithInvoice(): array
    {
        $account = Account::factory()->create(['account_type' => 'client']);
        $admin = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $admin->assignRole('admin');
        $invoice = $this->actingAs($admin)->postJson('/api/billing/manual-checkout', ['plan_key' => 'starter'])->assertCreated()->json('invoice');

        return [$admin, Invoice::findOrFail($invoice['id'])];
    }

    public function test_the_super_admin_saves_phonepe_and_secrets_never_come_back(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin)->postJson('/api/admin/billing/gateway-settings/phonepe', [
            'mode' => 'test', 'is_enabled' => true,
            'test_key_id' => 'TESTCLIENT', 'test_key_secret' => 'test-secret', 'test_client_version' => '1',
            'test_webhook_username' => 'waphub', 'test_webhook_secret' => 'hook-pass',
        ])->assertOk()->assertJsonPath('data.is_fully_configured', true);

        $row = collect($this->actingAs($admin)->getJson('/api/admin/billing/gateway-settings')->assertOk()->json('data'))->firstWhere('gateway', 'phonepe');
        $this->assertSame('1', $row['test_client_version']);
        $this->assertSame('waphub', $row['test_webhook_username']);
        $this->assertTrue($row['test_key_secret_set']);
        $this->assertStringEndsWith('/api/webhooks/phonepe', $row['webhook_url']);
        $this->assertStringNotContainsString('test-secret', json_encode($row));
        $this->assertStringNotContainsString('hook-pass', json_encode($row));

        // Without the Client Version PhonePe is not configured.
        PaymentGatewaySetting::where('gateway', 'phonepe')->update(['test_client_version' => null]);
        $this->assertFalse(PaymentGatewaySetting::firstWhere('gateway', 'phonepe')->isFullyConfigured());
    }

    public function test_the_test_button_asks_phonepe_for_a_token(): void
    {
        $this->configure();
        $this->fakePhonePe();
        $this->actingAs($this->superAdmin())->postJson('/api/admin/billing/gateway-settings/phonepe/test')->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'pg-sandbox/v1/oauth/token') && $r['client_version'] === '1' && $r['grant_type'] === 'client_credentials');
    }

    public function test_a_client_pays_on_phonepe_and_the_invoice_is_paid_only_after_phonepe_confirms_the_amount(): void
    {
        $this->configure();
        [$admin, $invoice] = $this->clientWithInvoice();
        $paise = (int) round((float) $invoice->total_amount * 100);

        $this->fakePhonePe('COMPLETED', $paise);
        $order = $this->actingAs($admin)->postJson("/api/billing/invoices/{$invoice->id}/pay", ['gateway' => 'phonepe'])->assertCreated()
            ->assertJsonPath('redirect_url', 'https://mercury-uat.phonepe.com/transact/abc')->json();
        $this->assertSame('phonepe', $invoice->fresh()->payment_gateway);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/checkout/v2/pay') && $r['amount'] === $paise
            && str_contains($r['paymentFlow']['merchantUrls']['redirectUrl'], '/billing/phonepe-return?order='.$order['order_id'])
            && $r->header('Authorization')[0] === 'O-Bearer O-TOKEN');

        // A different order id than the invoice's is refused.
        $this->actingAs($admin)->postJson('/api/billing/verify-payment', ['invoice_id' => $invoice->id, 'phonepe_order_id' => 'SOMETHING-ELSE'])->assertStatus(422);

        $this->actingAs($admin)->postJson('/api/billing/verify-payment', ['invoice_id' => $invoice->id, 'phonepe_order_id' => $order['order_id']])->assertOk();
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_a_pending_or_short_payment_is_not_credited(): void
    {
        $this->configure();
        [$admin, $invoice] = $this->clientWithInvoice();
        $this->fakePhonePe('PENDING');
        $orderId = $this->actingAs($admin)->postJson("/api/billing/invoices/{$invoice->id}/pay", ['gateway' => 'phonepe'])->json('order_id');

        $this->actingAs($admin)->postJson('/api/billing/verify-payment', ['invoice_id' => $invoice->id, 'phonepe_order_id' => $orderId])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'PhonePe has not confirmed'));

        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakePhonePe('COMPLETED', 100); // ₹1 only
        $this->actingAs($admin)->postJson('/api/billing/verify-payment', ['invoice_id' => $invoice->id, 'phonepe_order_id' => $orderId])->assertStatus(422);
        $this->assertSame('pending', $invoice->fresh()->status);
    }

    public function test_the_signed_webhook_credits_and_a_wrong_signature_is_rejected(): void
    {
        $this->configure();
        [$admin, $invoice] = $this->clientWithInvoice();
        $this->fakePhonePe();
        $orderId = $this->actingAs($admin)->postJson("/api/billing/invoices/{$invoice->id}/pay", ['gateway' => 'phonepe'])->json('order_id');
        $body = ['event' => 'checkout.order.completed', 'payload' => ['merchantOrderId' => $orderId, 'orderId' => 'OMO123', 'state' => 'COMPLETED', 'paymentDetails' => [['transactionId' => 'T-1']]]];

        $this->postJson('/api/webhooks/phonepe', $body, ['Authorization' => hash('sha256', 'waphub:wrong')])->assertStatus(400);
        $this->assertSame('pending', $invoice->fresh()->status);

        $this->postJson('/api/webhooks/phonepe', $body, ['Authorization' => hash('sha256', 'waphub:hook-pass')])->assertOk();
        $this->assertSame('paid', $invoice->fresh()->status);
    }
}
