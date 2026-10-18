<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Message wallet for the Meta (official API) plans (owner decision 2026-10-17, AiSensy model):
 * WapHub pays Meta, and a client pays WapHub per message from a prepaid wallet, by category
 * (marketing / utility / authentication / service). The first N service messages of each month
 * are free (default 1,000). Rates and N are PlatformSetting values the Super Admin edits.
 *
 * Money is stored in whole milli-rupees (₹0.001) as integers: ₹0.145 = 145, ₹1.09 = 1090,
 * so no rate or balance is ever rounded.
 *
 * Meta Growth / Meta Pro move to billing_model 'wallet' with no message cap (the plan fee pays
 * for features). A running Meta term keeps the terms it was bought with until renewal. QR and
 * CRM plans are not touched. The website-signup trial becomes 14 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained('accounts')->cascadeOnDelete();
            $table->bigInteger('balance_milli')->default(0);
            // The month (YYYY-MM, India time) the free service count below belongs to.
            $table->string('free_month', 7)->nullable();
            $table->unsignedInteger('free_service_used')->default(0);
            $table->timestamps();
        });

        Schema::create('message_wallet_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
            // recharge | charge | adjust
            $table->string('type', 20);
            // Signed: + for money in, - for a charge.
            $table->bigInteger('amount_milli');
            $table->bigInteger('balance_after_milli');
            // marketing | utility | authentication | service (charges only)
            $table->string('category', 20)->nullable();
            // One charge per sent message, one credit per paid invoice: a repeat is refused by the index.
            $table->unsignedBigInteger('dispatch_log_id')->nullable()->unique();
            $table->unsignedBigInteger('invoice_id')->nullable()->unique();
            $table->string('note', 255)->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
            $table->index(['account_id', 'created_at']);
        });

        Schema::table('message_dispatch_logs', function (Blueprint $table) {
            // What a group send is billed as (set on the batch row, inherited by its recipients).
            $table->string('wallet_category', 20)->nullable();
            // Set once this sent message has been counted against the wallet (free or charged).
            $table->timestamp('wallet_charged_at')->nullable();
            $table->bigInteger('wallet_charge_milli')->nullable();
        });

        $now = now();
        DB::table('plans')->whereIn('slug', ['meta_growth', 'meta_pro'])->update([
            'billing_model' => 'wallet',
            'total_allocated_messages' => null,
            'marketing_message_limit' => null,
            'updated_at' => $now,
        ]);
        DB::table('plans')->where('slug', 'meta_growth')->update([
            'description' => 'Official Meta WhatsApp API. Pay per message from your wallet (first 1,000 service messages a month free), journey builder, WhatsApp Flows and Meta templates.',
        ]);
        DB::table('plans')->where('slug', 'meta_pro')->update([
            'description' => 'Official Meta WhatsApp API with CRM, Meta Ads and social. Pay per message from your wallet (first 1,000 service messages a month free).',
        ]);

        // The plan's whatsapp_send allowance was the message cap; the wallet replaces it.
        $sendId = DB::table('capabilities')->where('slug', 'whatsapp_send')->value('id');
        $metaPlanIds = DB::table('plans')->whereIn('slug', ['meta_growth', 'meta_pro'])->pluck('id');
        if ($sendId !== null && $metaPlanIds->isNotEmpty()) {
            DB::table('plan_entitlements')->whereIn('plan_id', $metaPlanIds)->where('capability_id', $sendId)->update(['usage_limit' => null, 'updated_at' => $now]);
        }

        // The signup trial length is Website Content brand.trial_days (default now 14): a saved
        // value still at the old default (7) moves to 14; a value the Super Admin chose stays.
        $brand = DB::table('site_contents')->where('key', 'brand')->first();
        if ($brand !== null) {
            $value = json_decode((string) $brand->value, true);
            if (is_array($value) && (int) ($value['trial_days'] ?? 0) === 7) {
                $value['trial_days'] = 14;
                DB::table('site_contents')->where('key', 'brand')->update(['value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'updated_at' => $now]);
                \Illuminate\Support\Facades\Cache::forget('public_site:content:v1');
            }
        }

        DB::table('plans')->where('slug', 'trial')->update([
            'duration_days' => 14,
            'description' => 'Website signup trial: Starter features, 50 messages, 14 days.',
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('plans')->where('slug', 'trial')->update(['duration_days' => 7, 'description' => 'Website signup trial: Starter features, 50 messages, 7 days.']);
        DB::table('plans')->where('slug', 'meta_growth')->update(['billing_model' => 'flat_quota', 'total_allocated_messages' => 5000, 'marketing_message_limit' => 2500,
            'description' => '5,000 messages a month on the official Meta WhatsApp API (up to 2,500 marketing), journey builder, WhatsApp Flows and Meta templates.']);
        DB::table('plans')->where('slug', 'meta_pro')->update(['billing_model' => 'flat_quota', 'total_allocated_messages' => 10000, 'marketing_message_limit' => 4000,
            'description' => '10,000 messages a month on the official Meta WhatsApp API (up to 4,000 marketing), CRM, Meta Ads, journey builder, WhatsApp Flows, templates and broadcasts.']);
        $sendId = DB::table('capabilities')->where('slug', 'whatsapp_send')->value('id');
        foreach (['meta_growth' => 5000, 'meta_pro' => 10000] as $slug => $limit) {
            $planId = DB::table('plans')->where('slug', $slug)->value('id');
            if ($sendId !== null && $planId !== null) {
                DB::table('plan_entitlements')->where('plan_id', $planId)->where('capability_id', $sendId)->update(['usage_limit' => $limit]);
            }
        }

        Schema::table('message_dispatch_logs', function (Blueprint $table) {
            $table->dropColumn(['wallet_category', 'wallet_charged_at', 'wallet_charge_milli']);
        });
        Schema::dropIfExists('message_wallet_entries');
        Schema::dropIfExists('message_wallets');
    }
};
