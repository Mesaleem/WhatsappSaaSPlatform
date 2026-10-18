<?php

use App\Models\Account;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\User;
use App\Services\Access\PlanManagementService;
use App\Services\Billing\InvoiceCreditService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/**
 * QA test logins (owner request 2026-10-18): one client account per plan -- Starter, CRM, Meta
 * Growth, Meta Pro and a Custom plan -- each with one admin user, so every plan can be tested on
 * the server straight after `php artisan migrate`.
 *
 * Each account buys its plan the real way (an invoice with the plan's terms, marked paid through
 * InvoiceCreditService), so it gets exactly the subscription, entitlements, limits and menu a
 * paying customer gets. The invoices are ₹0 and marked as QA, so platform revenue is unchanged.
 * The Custom plan is a private plan built for its account (QR, every feature incl. native groups,
 * 10 users), as the Super Admin would build one.
 *
 * Only the bcrypt HASH of the shared password is here; the password itself was given to the owner
 * separately (never in the repository). Change it, or run `migrate:rollback --step=1` to remove
 * all five, once testing is done. Safe to run twice: an existing account/user is left alone.
 */
return new class extends Migration
{
    private const PASSWORD_HASH = '$2y$12$eMY6IKrlvCd/FFuv0Mh5AeEKoUaiClb7E.cxfXAJHDwyL46FVVpOq';

    private const CUSTOM_SLUG = 'qa_custom';

    /** plan slug => [company, email, user name] */
    private const USERS = [
        'starter' => ['QA Starter', 'qa.starter@waphub.test', 'QA Starter Admin'],
        'crm' => ['QA CRM', 'qa.crm@waphub.test', 'QA CRM Admin'],
        'meta_growth' => ['QA Meta Growth', 'qa.metagrowth@waphub.test', 'QA Meta Growth Admin'],
        'meta_pro' => ['QA Meta Pro', 'qa.metapro@waphub.test', 'QA Meta Pro Admin'],
        self::CUSTOM_SLUG => ['QA Custom', 'qa.custom@waphub.test', 'QA Custom Admin'],
    ];

    public function up(): void
    {
        // The roles come from RolePermissionSeeder; without them (a bare database) there is nothing to log in to.
        if (! Role::query()->where('name', 'admin')->where('guard_name', 'web')->exists()) {
            return;
        }

        foreach (self::USERS as $slug => [$company, $email, $name]) {
            if (User::query()->where('email', $email)->exists()) {
                continue;
            }

            DB::transaction(function () use ($slug, $company, $email, $name) {
                $account = Account::query()->create(['account_type' => 'client', 'company_name' => $company, 'status' => 'active']);

                $plan = $slug === self::CUSTOM_SLUG ? $this->customPlan($account) : Plan::query()->where('slug', $slug)->first();
                if ($plan !== null) {
                    $this->buy($account, $plan);
                }

                $user = new User(['name' => $name, 'email' => $email]);
                $user->forceFill(['account_id' => $account->id, 'is_active' => true, 'password' => \Illuminate\Support\Str::random(40)]);
                $user->save();
                $user->assignRole('admin');
                // The stored hash goes in as it is: the model's `hashed` cast refuses a hash whose cost differs
                // from this server's BCRYPT_ROUNDS, while checking a password at login works with any cost.
                DB::table('users')->where('id', $user->id)->update(['password' => self::PASSWORD_HASH]);
            });
        }
    }

    public function down(): void
    {
        foreach (self::USERS as [$company, $email]) {
            $user = User::query()->where('email', $email)->first();
            $accountId = $user?->account_id;
            $user?->roles()->detach();
            $user?->forceDelete();
            if ($accountId !== null) {
                Invoice::query()->where('account_id', $accountId)->delete();
                Account::query()->whereKey($accountId)->where('company_name', $company)->delete();
            }
        }
        Plan::query()->where('slug', self::CUSTOM_SLUG)->delete();
    }

    /** A private plan for this account only, as the Super Admin builds one (Plans -> Custom). */
    private function customPlan(Account $account): Plan
    {
        return app(PlanManagementService::class)->create(self::CUSTOM_SLUG, [
            'label' => 'Custom (QA)',
            'price' => 0,
            'duration_days' => 30,
            'description' => 'QA test custom plan: QR engine, every feature, native WhatsApp groups, 10 users.',
            'engine_type' => 'qr',
            'billing_model' => 'unlimited',
            'total_allocated_messages' => null,
            'max_users' => 10,
            'max_meta_templates' => null,
            'max_flows' => null,
            'max_broadcasts_per_month' => null,
            'marketing_message_limit' => null,
            'is_public' => false,
            'account_id' => $account->id,
        ], ['whatsapp_send', 'whatsapp_groups', 'crm', 'journey_automation', 'social', 'ads', 'ai', 'external_api']);
    }

    /** Buys the plan the way a customer does: an invoice with the plan's terms, then paid. ₹0, so revenue is unchanged. */
    private function buy(Account $account, Plan $plan): void
    {
        $invoice = new Invoice([
            'account_id' => $account->id,
            'invoice_number' => 'QA-'.strtoupper($plan->slug).'-'.$account->id,
            'plan_key' => $plan->slug,
            'plan_label' => $plan->label,
            'amount' => 0,
            'tax_amount' => 0,
            'total_amount' => 0,
            'currency' => 'INR',
            'payment_gateway' => 'manual',
            'status' => 'pending',
        ]);
        $invoice->capturePlanTerms($plan)->save();

        app(InvoiceCreditService::class)->markPaidAndCreditQuota($invoice->id, 'qa_test_'.$account->id);
    }
};
