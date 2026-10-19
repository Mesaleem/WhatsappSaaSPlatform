<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ads, like Connexxa (2026-10-19): clicks next to spend / impressions (for CTR and CPC; CPM comes
 * from spend / impressions), and whether an ad lead was already a contact ("New vs existing").
 * Additive and nullable: rows from before stay unknown.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ad_campaign_daily_metrics', function (Blueprint $table) {
            $table->unsignedBigInteger('clicks')->nullable()->after('impressions');
        });
        Schema::table('ad_campaigns', function (Blueprint $table) {
            $table->unsignedBigInteger('last_clicks')->nullable()->after('last_impressions');
        });
        Schema::table('ad_attributions', function (Blueprint $table) {
            $table->boolean('contact_existing')->nullable()->after('contact_phone');
        });
    }

    public function down(): void
    {
        Schema::table('ad_attributions', fn (Blueprint $table) => $table->dropColumn('contact_existing'));
        Schema::table('ad_campaigns', fn (Blueprint $table) => $table->dropColumn('last_clicks'));
        Schema::table('ad_campaign_daily_metrics', fn (Blueprint $table) => $table->dropColumn('clicks'));
    }
};
