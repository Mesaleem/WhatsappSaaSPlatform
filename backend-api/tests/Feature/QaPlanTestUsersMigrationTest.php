<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Plan;
use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The QA test logins migration (owner request 2026-10-18): one admin per plan, each on its plan
 * exactly as a buyer would be, at ₹0, safe to run twice, removed by its rollback.
 */
class QaPlanTestUsersMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const EMAILS = [
        'qa.starter@waphub.test' => ['starter', 1],
        'qa.crm@waphub.test' => ['crm', 3],
        'qa.metagrowth@waphub.test' => ['meta_growth', 3],
        'qa.metapro@waphub.test' => ['meta_pro', 5],
        'qa.custom@waphub.test' => ['qa_custom', 10],
    ];

    private function migration(): object
    {
        return require database_path('migrations/2026_10_18_140000_create_qa_plan_test_users.php');
    }

    public function test_one_admin_per_plan_on_that_plan_at_no_charge(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        // RefreshDatabase already ran it on an empty database (no roles yet), which does nothing.
        $this->assertSame(0, User::query()->where('email', 'like', 'qa.%@waphub.test')->count());

        $this->migration()->up();
        $this->migration()->up(); // twice: nothing doubles

        foreach (self::EMAILS as $email => [$planKey, $users]) {
            $user = User::query()->where('email', $email)->firstOrFail();
            $this->assertTrue($user->hasRole('admin'), $email);
            $this->assertTrue((bool) $user->is_active);
            $this->assertStringStartsWith('$2y$', $user->password);

            $account = $user->account;
            $this->assertSame('client', $account->account_type);
            $this->assertTrue($account->hasActiveSubscription(), $email);
            $this->assertSame($users, $account->currentSubscription->max_users, $email);
            $this->assertSame(1, Invoice::query()->where('account_id', $account->id)->where('plan_key', $planKey)->where('status', 'paid')->count(), $email);
        }
        $this->assertSame(0.0, (float) Invoice::query()->where('invoice_number', 'like', 'QA-%')->sum('total_amount'), 'platform revenue is unchanged');
        $this->assertSame(1, User::query()->where('email', 'qa.starter@waphub.test')->count());

        $custom = Plan::query()->where('slug', 'qa_custom')->firstOrFail();
        $this->assertFalse((bool) $custom->is_public);
        $this->assertSame(User::query()->where('email', 'qa.custom@waphub.test')->value('account_id'), $custom->account_id);

        // The website and other clients never see the custom plan.
        $this->getJson('/api/public/plans')->assertOk()->assertJsonMissing(['key' => 'qa_custom']);

        $this->migration()->down();
        $this->assertSame(0, User::query()->where('email', 'like', 'qa.%@waphub.test')->count());
        $this->assertNull(Plan::query()->where('slug', 'qa_custom')->first());
    }
}
