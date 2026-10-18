<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\MessageDispatchLog;
use App\Models\MessageTemplate;
use App\Models\MessageWallet;
use App\Models\MessageWalletEntry;
use App\Models\Plan;
use App\Models\User;
use App\Models\WhatsAppSession;
use App\Services\Billing\InvoiceCreditService;
use App\Services\Billing\MessageWalletService;
use App\Services\Templates\TemplateMessageDispatcher;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Message wallet of the Meta plans (owner decision 2026-10-17, AiSensy model): WapHub pays Meta,
 * the client pays per sent message from a prepaid wallet by category; the first 1,000 service
 * messages of a month are free; QR and CRM plans are not touched.
 */
class MessageWalletTest extends TestCase
{
    use RefreshDatabase;

    private const RECIPIENT = '919999999999';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    private function clientOn(string $slug): Account
    {
        $account = Account::factory()->create(['account_type' => 'client']);
        $plan = Plan::where('slug', $slug)->firstOrFail();
        $invoice = new Invoice([
            'account_id' => $account->id, 'invoice_number' => 'INV-'.uniqid(), 'plan_key' => $slug, 'plan_label' => $plan->label,
            'amount' => $plan->price, 'tax_amount' => 0, 'total_amount' => $plan->price, 'currency' => 'INR',
            'payment_gateway' => 'manual', 'status' => 'pending',
        ]);
        $invoice->capturePlanTerms($plan)->save();
        app(InvoiceCreditService::class)->markPaidAndCreditQuota($invoice->id, 'pay_'.uniqid());

        return $account->fresh();
    }

    private function metaClient(): Account
    {
        $account = $this->clientOn('meta_growth');
        WhatsAppSession::create([
            'account_id' => $account->id, 'status' => 'connected',
            'meta_phone_number_id' => '1098'.random_int(100000000, 999999999),
            'meta_waba_id' => '123456789012345',
            'meta_access_token' => 'EAAG_test_token_0123456789',
        ]);

        return $account;
    }

    private function template(Account $account, string $category): MessageTemplate
    {
        return MessageTemplate::create([
            'account_id' => $account->id, 'template_code' => 'TPL_'.strtoupper(Str::random(6)), 'title' => 'Offer',
            'template_body' => 'Hello {{name}}.', 'status' => 'approved',
            'language' => 'en_US', 'category' => $category, 'meta_template_name' => 'offer_'.strtolower(Str::random(4)),
        ]);
    }

    private function fakeMeta(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.'.Str::random(8)]]], 200)]);
    }

    private function balance(Account $account): float
    {
        return (int) MessageWallet::where('account_id', $account->id)->value('balance_milli') / 1000;
    }

    private function fund(Account $account, float $rupees): void
    {
        app(MessageWalletService::class)->credit($account, (int) round($rupees * 1000), MessageWalletEntry::TYPE_ADJUST, null, 'test');
    }

    /** A sent free-text (service) message, recorded the way every send path records it. */
    private function sentServiceMessage(Account $account): MessageDispatchLog
    {
        return MessageDispatchLog::record($account->id, 'inbox', self::RECIPIENT, success: true, referenceType: 'text', messagePreview: 'hi');
    }

    public function test_the_meta_plans_bill_from_the_wallet_with_no_message_cap(): void
    {
        foreach (['meta_growth', 'meta_pro'] as $slug) {
            $plan = Plan::where('slug', $slug)->firstOrFail();
            $this->assertSame('wallet', $plan->billing_model);
            $this->assertNull($plan->total_allocated_messages);
        }
        $subscription = $this->metaClient()->currentSubscription;
        $this->assertSame('wallet', $subscription->billing_model);
        $this->assertSame('active', $subscription->computeStatus());
    }

    public function test_a_marketing_template_needs_wallet_money_and_is_charged_its_rate(): void
    {
        $this->fakeMeta();
        $account = $this->metaClient();
        $template = $this->template($account, 'MARKETING');

        $refused = TemplateMessageDispatcher::dispatch($account->id, $template->id, self::RECIPIENT, ['name' => 'Bob']);
        $this->assertSame('quota_exhausted', $refused['status']);
        $this->assertStringContainsString('wallet', $refused['message']);
        Http::assertNothingSent();

        $this->fund($account, 5);
        $sent = TemplateMessageDispatcher::dispatch($account->id, $template->id, self::RECIPIENT, ['name' => 'Bob']);
        $this->assertSame('sent', $sent['status']);
        $this->assertEqualsWithDelta(5 - 1.09, $this->balance($account), 0.0001);
        $this->assertDatabaseHas('message_wallet_entries', ['account_id' => $account->id, 'type' => 'charge', 'category' => 'marketing', 'amount_milli' => -1090]);
    }

    public function test_a_utility_template_is_charged_the_utility_rate(): void
    {
        $this->fakeMeta();
        $account = $this->metaClient();
        $this->fund($account, 1);

        $this->assertSame('sent', TemplateMessageDispatcher::dispatch($account->id, $this->template($account, 'UTILITY')->id, self::RECIPIENT, ['name' => 'A'])['status']);
        $this->assertEqualsWithDelta(1 - 0.145, $this->balance($account), 0.0001);
    }

    public function test_service_messages_are_free_up_to_the_monthly_allowance_then_charged(): void
    {
        $account = $this->metaClient();
        app(MessageWalletService::class)->saveSettings(MessageWalletService::DEFAULT_RATES, 2);
        $this->fund($account, 1);

        $this->sentServiceMessage($account);
        $this->sentServiceMessage($account);
        $this->assertEqualsWithDelta(1.0, $this->balance($account), 0.0001, 'the first two are free');

        $this->sentServiceMessage($account);
        $this->assertEqualsWithDelta(1 - 0.145, $this->balance($account), 0.0001, 'the third is charged');
        $this->assertSame(0, app(MessageWalletService::class)->freeServiceLeft(MessageWallet::where('account_id', $account->id)->first()));
    }

    public function test_a_free_service_message_passes_the_gate_with_an_empty_wallet(): void
    {
        $account = $this->metaClient();
        $quota = app(\App\Services\Messaging\MessageQuotaService::class);

        $this->assertTrue($quota->walletCovers($account->currentSubscription, 1, 'service'));
        $this->assertFalse($quota->walletCovers($account->currentSubscription, 1, 'marketing'));
    }

    public function test_a_message_is_counted_once_and_a_failed_send_costs_nothing(): void
    {
        $account = $this->metaClient();
        app(MessageWalletService::class)->saveSettings(MessageWalletService::DEFAULT_RATES, 0);
        $this->fund($account, 1);

        $log = $this->sentServiceMessage($account);
        app(MessageWalletService::class)->chargeLog($log->fresh());
        $this->assertEqualsWithDelta(1 - 0.145, $this->balance($account), 0.0001);

        MessageDispatchLog::record($account->id, 'inbox', self::RECIPIENT, success: false, errorReason: 'engine down', referenceType: 'text');
        $this->assertEqualsWithDelta(1 - 0.145, $this->balance($account), 0.0001);
    }

    public function test_qr_and_crm_plans_never_touch_the_wallet(): void
    {
        foreach (['starter', 'crm'] as $slug) {
            $account = $this->clientOn($slug);
            $this->assertTrue(app(\App\Services\Messaging\MessageQuotaService::class)->walletCovers($account->currentSubscription, 1, 'marketing'));
            $this->sentServiceMessage($account);
            $this->assertSame(0, MessageWalletEntry::where('account_id', $account->id)->count(), "{$slug} is not charged");
        }
    }

    public function test_a_paid_recharge_invoice_credits_the_wallet_once(): void
    {
        $account = $this->metaClient();
        $owner = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $owner->assignRole('admin');

        $invoiceId = $this->actingAs($owner)->postJson('/api/billing/message-wallet/recharge', ['amount' => 500])->assertCreated()->json('invoice_id');
        $this->actingAs($owner)->postJson('/api/billing/message-wallet/recharge', ['amount' => 500])->assertStatus(409);

        $credit = app(InvoiceCreditService::class);
        $this->assertTrue($credit->markPaidAndCreditQuota($invoiceId, 'pay_1'));
        $this->assertFalse($credit->markPaidAndCreditQuota($invoiceId, 'pay_1'));
        $this->assertEqualsWithDelta(500.0, $this->balance($account), 0.0001);

        $wallet = $this->actingAs($owner)->getJson('/api/billing/message-wallet')->assertOk();
        $wallet->assertJsonPath('applies', true)->assertJsonPath('balance', 500)->assertJsonPath('rates.marketing', 1.09);
    }

    public function test_a_qr_client_cannot_open_a_wallet_recharge(): void
    {
        $account = $this->clientOn('starter');
        $owner = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $owner->assignRole('admin');

        $this->actingAs($owner)->postJson('/api/billing/message-wallet/recharge', ['amount' => 500])->assertStatus(422);
    }

    public function test_the_super_admin_edits_the_rates_and_credits_a_client(): void
    {
        $account = $this->metaClient();
        $superAdmin = User::factory()->create(['account_id' => null]);
        $superAdmin->assignRole('super_admin');
        $client = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $client->assignRole('admin');

        $this->actingAs($client)->putJson('/api/admin/message-wallet/settings', [])->assertForbidden();

        $this->actingAs($superAdmin)->putJson('/api/admin/message-wallet/settings', [
            'rates' => ['marketing' => 0.95, 'utility' => 0.12, 'authentication' => 0.12, 'service' => 0.1],
            'free_service_per_month' => 500,
        ])->assertOk();
        $this->assertSame(['marketing' => 950, 'utility' => 120, 'authentication' => 120, 'service' => 100], app(MessageWalletService::class)->rates());

        $this->actingAs($superAdmin)->postJson("/api/admin/message-wallet/accounts/{$account->id}/adjust", ['amount' => 50, 'note' => 'Welcome credit'])
            ->assertOk()->assertJsonPath('balance', 50);
    }

    public function test_the_signup_trial_lasts_14_days(): void
    {
        $this->assertSame(14, (int) Plan::where('slug', Plan::TRIAL_SLUG)->value('duration_days'));
        $this->assertSame(14, \App\Support\SiteContentDefaults::get('brand')['trial_days'], 'the signup trial length (Website Content)');
    }

    public function test_the_meta_plans_cost_1999_and_2999_a_month(): void
    {
        $this->assertSame(1999.0, (float) Plan::where('slug', 'meta_growth')->value('price'));
        $this->assertSame(2999.0, (float) Plan::where('slug', 'meta_pro')->value('price'));
    }

    private function adminOf(Account $account): User
    {
        $admin = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $admin->assignRole('admin');

        return $admin;
    }

    public function test_the_client_is_told_when_the_free_service_messages_are_used_up(): void
    {
        $account = $this->metaClient();
        $admin = $this->adminOf($account);
        app(MessageWalletService::class)->saveSettings(MessageWalletService::DEFAULT_RATES, 2);

        $this->sentServiceMessage($account);
        $this->assertDatabaseMissing('in_app_notifications', ['user_id' => $admin->id, 'title' => 'Free service messages used up']);

        $this->sentServiceMessage($account);
        $this->assertDatabaseHas('in_app_notifications', ['user_id' => $admin->id, 'title' => 'Free service messages used up']);
    }

    public function test_the_client_is_told_when_the_wallet_runs_low_and_when_it_is_empty(): void
    {
        $account = $this->metaClient();
        $admin = $this->adminOf($account);
        app(MessageWalletService::class)->saveSettings(['marketing' => 60000, 'utility' => 145, 'authentication' => 145, 'service' => 145], 0);
        $this->fund($account, 150);

        // ₹150 -> ₹149.855 (a service message) -> ₹89.855 (a marketing one): crosses ₹100.
        $this->sentServiceMessage($account);
        MessageDispatchLog::record($account->id, 'api', self::RECIPIENT, success: true, referenceType: 'text', walletCategory: 'marketing');
        $this->assertDatabaseHas('in_app_notifications', ['user_id' => $admin->id, 'title' => 'Message wallet is running low']);

        // Two more marketing charges: ₹29.855, then below zero -- empty.
        MessageDispatchLog::record($account->id, 'api', self::RECIPIENT, success: true, referenceType: 'text', walletCategory: 'marketing');
        MessageDispatchLog::record($account->id, 'api', self::RECIPIENT, success: true, referenceType: 'text', walletCategory: 'marketing');
        $this->assertDatabaseHas('in_app_notifications', ['user_id' => $admin->id, 'title' => 'Message wallet is empty']);
    }
}
