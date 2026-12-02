<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Ads + CRM" plan (owner requests 2026-12-02; slug kept as meta_ads_crm): run Facebook /
 * Instagram lead ads and work the leads in the CRM.
 *
 * ₹1,499 / 30 days, public, QR engine, 3 users. Capabilities ads + crm + social (social is what
 * connects the Facebook Page / ad account; PlanManagementService adds it to any plan with ads).
 * QR is used for the new-lead WhatsApp alert and for CRM quotations / invoices; there is no
 * general sending (no whatsapp_send), journeys or AI. Lead-form ads on QR need the qr/ads
 * provider row that 2026_12_02_120000_three_plan_lineup switches on.
 * Price and limits are editable in Super Admin → Plans.
 */
return new class extends Migration
{
    private const SLUG = 'meta_ads_crm';

    private const CAPABILITIES = ['ads', 'crm', 'social'];

    public function up(): void
    {
        // A fresh database has no plans or capabilities yet: the foundation seeder creates this plan there.
        if (! Schema::hasTable('plans') || DB::table('plans')->where('slug', self::SLUG)->exists()
            || ! DB::table('plans')->exists() || DB::table('capabilities')->whereIn('slug', self::CAPABILITIES)->count() !== count(self::CAPABILITIES)) {
            return;
        }

        $now = now();
        $planId = DB::table('plans')->insertGetId([
            'slug' => self::SLUG,
            'label' => 'Ads + CRM',
            'price' => 1499.00,
            'duration_days' => 30,
            'description' => 'Run Facebook and Instagram lead ads, work every lead in the CRM, get a WhatsApp alert for each new lead, and send quotations and invoices on WhatsApp (QR).',
            'engine_type' => 'qr',
            'billing_model' => 'unlimited',
            'rate_per_message' => null,
            'total_allocated_messages' => null,
            'included_credits' => 0,
            'is_active' => true,
            'is_public' => true,
            'account_id' => null,
            'max_users' => 3,
            'max_meta_templates' => 0,
            'max_flows' => 0,
            'max_broadcasts_per_month' => 0,
            'marketing_message_limit' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (DB::table('capabilities')->whereIn('slug', self::CAPABILITIES)->pluck('id') as $capabilityId) {
            DB::table('plan_entitlements')->insert([
                'plan_id' => $planId, 'capability_id' => $capabilityId, 'usage_limit' => null,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $plan = DB::table('plans')->where('slug', self::SLUG)->first();
        // A plan someone has paid for stays (its invoices point at it); only retire it.
        if ($plan && DB::table('invoices')->where('plan_key', self::SLUG)->exists()) {
            DB::table('plans')->where('id', $plan->id)->update(['is_active' => false, 'updated_at' => now()]);
        } elseif ($plan) {
            DB::table('plan_entitlements')->where('plan_id', $plan->id)->delete();
            DB::table('plans')->where('id', $plan->id)->delete();
        }
    }
};
