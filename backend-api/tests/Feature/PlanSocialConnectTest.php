<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\InvoiceCreditService;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2026-10-19 (QA): a Meta Pro client was told "Facebook / Instagram is not enabled for this account"
 * because the connect check still read the old per-account allow_* switches. For a client on a plan
 * the plan decides: Social / Ads in the plan → its Facebook Page, Instagram and ad account connect.
 */
class PlanSocialConnectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    private function clientOn(string $slug): Account
    {
        $account = Account::factory()->create(['account_type' => 'client', 'allow_facebook' => false, 'allow_instagram' => false]);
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

    public function test_a_meta_pro_client_may_connect_facebook_and_instagram_without_the_old_switches(): void
    {
        $client = $this->clientOn('meta_pro');

        foreach (['facebook_page', 'instagram', 'meta_ad_account'] as $asset) {
            $this->assertTrue($client->hasSocialPlatformEnabled($asset), $asset);
        }

        $user = User::factory()->create(['account_id' => $client->id, 'is_active' => true]);
        $user->assignRole('admin');
        $meta = collect($this->actingAs($user)->getJson('/api/social/providers')->assertOk()->json('data'))->firstWhere('key', 'meta');
        $this->assertTrue($meta['enabled_for_account']);
    }

    public function test_a_plan_without_social_still_may_not(): void
    {
        $client = $this->clientOn('starter');

        $this->assertFalse($client->hasSocialPlatformEnabled('facebook_page'));
        $this->assertFalse($client->planAllowsMetaAssets());
    }
}
