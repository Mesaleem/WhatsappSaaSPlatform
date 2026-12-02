<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-02 (owner decision): the platform sells exactly
 *   Starter (QR WhatsApp, ₹599) · Education (₹1,499) · Ads + CRM (₹1,499) · Custom (per client, made by the
 *   Super Admin) · Free Trial (14 days, limited; anything else sends the client to upgrade).
 * Every other built-in plan (Growth, Business, CRM, Meta Growth, Meta Pro) is retired: not on sale, not offered in
 * Manage Clients, not listed on the dashboard. A retired plan's row stays (invoices and current subscriptions point
 * at it); a client on one keeps its current term and moves to one of the plans above at renewal.
 *
 * Idempotent; down() puts the previous flags and price back.
 */
return new class extends Migration
{
    public const RETIRED = ['growth', 'business', 'crm', 'meta_growth', 'meta_pro'];

    public function up(): void
    {
        if (! Schema::hasTable('plans')) {
            return;
        }
        $now = now();
        $builtIn = fn () => DB::table('plans')->whereNull('account_id');

        $builtIn()->whereIn('slug', self::RETIRED)->update(['is_active' => false, 'is_public' => false, 'updated_at' => $now]);
        $builtIn()->whereIn('slug', ['starter', 'education', 'meta_ads_crm'])->update(['is_active' => true, 'is_public' => true, 'updated_at' => $now]);
        $builtIn()->where('slug', 'starter')->update(['price' => 599, 'updated_at' => $now]);
        $builtIn()->where('slug', 'education')->update(['price' => 1499, 'updated_at' => $now]);
        $builtIn()->where('slug', 'meta_ads_crm')->update(['price' => 1499, 'updated_at' => $now]);
        // The trial is never sold: it is given at website sign-up (or by the Super Admin) for 14 days.
        $builtIn()->where('slug', 'trial')->update(['is_active' => true, 'is_public' => false, 'duration_days' => 14, 'updated_at' => $now]);
        // The public website caches its plan list; drop it so the new line-up shows at once.
        \Illuminate\Support\Facades\Cache::forget(\App\Http\Controllers\Api\PublicSiteController::PLANS_CACHE_KEY);
    }

    public function down(): void
    {
        if (! Schema::hasTable('plans')) {
            return;
        }
        $now = now();
        // Before: CRM, Meta Growth and Meta Pro were hidden but still active; Growth and Business inactive.
        DB::table('plans')->whereNull('account_id')->whereIn('slug', ['crm', 'meta_growth', 'meta_pro'])->update(['is_active' => true, 'updated_at' => $now]);
        DB::table('plans')->whereNull('account_id')->where('slug', 'education')->update(['price' => 699, 'updated_at' => $now]);
    }
};
