<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Education plan (owner request 2026-10-19): a low-price plan for a tuition class, coaching centre
 * or college that wants ONLY the education features — students and parents (with Excel import),
 * classes / batches, attendance with absent alerts, fees with reminders and paid receipts, tests
 * and results, announcements (holiday, timing change, notes) and the weekly / monthly / quarterly
 * report to parents, plus posting into the institute's WhatsApp groups.
 *
 * ₹699 / 30 days, the QR (Baileys) engine, unlimited messages, 2 users. Capabilities:
 * industry_education, billing_collections (fees) and whatsapp_groups. No whatsapp_send, so no
 * general Send Notification / bulk / templates menu. Buying it also sets the Education industry up
 * for the account (PlanEntitlementReconciliationService::assignPlanIndustries).
 *
 * HIDDEN (owner, 2026-10-19): not on the website or in a client's plan list. The Super Admin gives
 * it to an institute that asks (Create Client / an invoice with plan_key `education`); the price and
 * limits are editable in Super Admin → Plans.
 */
return new class extends Migration
{
    private const CAPABILITIES = ['industry_education', 'billing_collections', 'whatsapp_groups'];

    public function up(): void
    {
        // A fresh database has no plans or capabilities yet: the foundation seeder creates this plan there.
        if (! Schema::hasTable('plans') || DB::table('plans')->where('slug', 'education')->exists()
            || ! DB::table('plans')->exists() || ! DB::table('capabilities')->where('slug', 'industry_education')->exists()) {
            return;
        }
        $now = now();

        $planId = DB::table('plans')->insertGetId([
            'slug' => 'education',
            'label' => 'Education',
            'price' => 699.00,
            'duration_days' => 30,
            'description' => 'For tuition classes, coaching and colleges: students, attendance, fees, tests and parent alerts on WhatsApp (QR).',
            'engine_type' => 'qr',
            'billing_model' => 'unlimited',
            'rate_per_message' => null,
            'total_allocated_messages' => null,
            'included_credits' => 0,
            'is_active' => true,
            'is_public' => false,
            'account_id' => null,
            'max_users' => 2,
            'max_meta_templates' => 0,
            'max_flows' => 0,
            'max_broadcasts_per_month' => 0,
            'marketing_message_limit' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $capabilityIds = DB::table('capabilities')->whereIn('slug', self::CAPABILITIES)->pluck('id');
        foreach ($capabilityIds as $capabilityId) {
            DB::table('plan_entitlements')->insert([
                'plan_id' => $planId, 'capability_id' => $capabilityId, 'usage_limit' => null,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $plan = DB::table('plans')->where('slug', 'education')->first();
        // A plan someone has paid for stays (its invoices point at it); only retire it.
        if ($plan && DB::table('invoices')->where('plan_key', 'education')->exists()) {
            DB::table('plans')->where('id', $plan->id)->update(['is_active' => false, 'updated_at' => now()]);
        } elseif ($plan) {
            DB::table('plan_entitlements')->where('plan_id', $plan->id)->delete();
            DB::table('plans')->where('id', $plan->id)->delete();
        }
    }
};
