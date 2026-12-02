<?php

namespace Tests\Feature;

use App\Models\EmailVerificationCode;
use App\Models\Plan;
use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 2026-12-02 (owner): the plans are Starter (₹599, QR WhatsApp), Education (₹1,499), Ads + CRM (₹1,499), Custom
 * and the 14-day Free Trial. The other built-in plans are retired (migration 2026_12_02_190000): not on sale and
 * not offered when a client is created. A trial client is flagged for the app (locked menu → upgrade).
 */
class FivePlanLineupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        // The test database is migrated before the seeder adds the plans; apply the line-up as on a real database.
        (require database_path('migrations/2026_12_02_190000_five_plan_lineup.php'))->up();
    }

    public function test_only_the_five_plans_are_offered(): void
    {
        $this->assertSame(['education', 'meta_ads_crm', 'starter'], Plan::whereNull('account_id')->where('is_public', true)->where('is_active', true)->orderBy('slug')->pluck('slug')->all());
        $this->assertSame(['599.00', '1499.00', '1499.00'], array_map(fn ($s) => (string) Plan::where('slug', $s)->value('price'), ['starter', 'education', 'meta_ads_crm']));
        $trial = Plan::where('slug', Plan::TRIAL_SLUG)->firstOrFail();
        $this->assertTrue($trial->is_active);
        $this->assertFalse((bool) $trial->is_public);
        $this->assertSame(14, (int) $trial->duration_days);
        foreach (['growth', 'business', 'crm', 'meta_growth', 'meta_pro'] as $retired) {
            $this->assertFalse((bool) Plan::where('slug', $retired)->value('is_active'), $retired);
        }

        $public = collect($this->getJson('/api/public/plans')->assertOk()->json('data'))->pluck('key')->sort()->values()->all();
        $this->assertSame(['education', 'meta_ads_crm', 'starter'], $public);
    }

    public function test_a_retired_plan_cannot_be_given_to_a_new_client(): void
    {
        $super = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $super->assignRole('super_admin');
        $body = fn (string $plan) => [
            'company_name' => "Client {$plan}", 'admin_name' => 'Owner', 'admin_email' => "{$plan}-".Str::random(6).'@x.test',
            'admin_password' => 'secret-pass', 'primary_phone' => '9800000000', 'admin_phone' => '9800000001',
            'module_assignment' => 'both', 'plan_key' => $plan, 'payment_method' => 'cash',
        ];
        foreach (['crm', 'meta_pro', 'growth'] as $retired) {
            $this->actingAs($super)->postJson('/api/admin/accounts', $body($retired))->assertStatus(422)->assertJsonValidationErrors('plan_key');
        }
        foreach (['starter', 'education', 'meta_ads_crm'] as $onSale) {
            $this->actingAs($super)->postJson('/api/admin/accounts', $body($onSale))->assertCreated();
        }
    }

    public function test_a_website_signup_is_on_the_trial_and_the_app_knows_it(): void
    {
        Mail::fake();
        EmailVerificationCode::updateOrCreate(['email' => 'asha@acme.test'], ['code_hash' => Hash::make('123456'), 'attempts' => 0, 'expires_at' => now()->addMinutes(10)]);
        $token = $this->postJson('/api/auth/register', [
            'company_name' => 'Acme Traders', 'name' => 'Asha', 'email' => 'asha@acme.test', 'phone' => '+919800000000',
            'password' => 'secret-pass', 'password_confirmation' => 'secret-pass', 'accept_terms' => true, 'email_code' => '123456',
        ])->assertCreated()->json('token');

        $me = $this->withToken((string) $token)->getJson('/api/auth/me')->assertOk();
        $this->assertTrue($me->json('user.account.on_trial'));
        // Trial = Starter's sending only: no CRM, no school, no ads.
        $this->assertFalse((bool) $me->json('capabilities.crm'));
        $this->assertFalse((bool) $me->json('capabilities.industry_education'));
        $this->withToken((string) $token)->getJson('/api/crm/leads')->assertForbidden();
    }
}
