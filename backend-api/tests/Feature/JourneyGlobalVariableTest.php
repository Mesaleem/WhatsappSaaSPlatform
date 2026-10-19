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

/** Global journey variables (owner request 2026-10-18): one list per client, offered in every journey. */
class JourneyGlobalVariableTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/whatsapp/global-variables';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    private function user(string $slug = 'meta_growth'): User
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

    public function test_a_client_saves_and_reads_its_global_variables(): void
    {
        $user = $this->user();
        $this->actingAs($user)->putJson(self::URL, ['variables' => [
            ['name' => 'support_phone', 'data_type' => 'string', 'default_value' => '+91 98765 43210'],
            ['name' => 'opening_hours', 'data_type' => 'dictionary', 'default_value' => '{"mon":"9-6"}'],
            ['name' => 'launch_date', 'data_type' => 'date'],
        ]])->assertOk()->assertJsonCount(3, 'data');

        $this->actingAs($user)->getJson(self::URL)->assertOk()->assertJsonPath('data.0.name', 'launch_date')->assertJsonPath('data.2.default_value', '+91 98765 43210');

        // Replacing the list removes what is no longer there; another client never sees them.
        $this->actingAs($user)->putJson(self::URL, ['variables' => [['name' => 'support_phone', 'data_type' => 'string']]])->assertOk()->assertJsonCount(1, 'data');
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user())->getJson(self::URL)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_bad_names_types_and_duplicates_are_refused(): void
    {
        $user = $this->user();
        $this->actingAs($user)->putJson(self::URL, ['variables' => [['name' => '1bad', 'data_type' => 'string']]])->assertStatus(422);
        $this->actingAs($user)->putJson(self::URL, ['variables' => [['name' => 'x', 'data_type' => 'banana']]])->assertStatus(422);
        $this->actingAs($user)->putJson(self::URL, ['variables' => [['name' => 'x', 'data_type' => 'string'], ['name' => 'x', 'data_type' => 'number']]])->assertStatus(422);
    }

    public function test_plans_without_the_journey_builder_are_refused(): void
    {
        $this->actingAs($this->user('starter'))->getJson(self::URL)->assertForbidden();
    }
}
