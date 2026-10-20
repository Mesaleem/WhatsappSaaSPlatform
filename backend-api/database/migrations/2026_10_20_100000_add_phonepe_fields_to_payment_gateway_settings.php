<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PhonePe (owner request 2026-10-20) — PhonePe's Standard Checkout v2 signs in with a Client ID,
 * Client Secret AND a Client Version, and signs its webhooks with SHA256("username:password") of a
 * username and password the merchant picks in the PhonePe dashboard. Client ID / Secret use the
 * existing key_id / key_secret columns and the webhook password the existing webhook_secret
 * (encrypted); these are the two extra values, per mode. Nullable: Razorpay and Stripe never use them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_gateway_settings', function (Blueprint $table) {
            $table->string('test_client_version', 20)->nullable()->after('test_webhook_secret');
            $table->string('test_webhook_username', 120)->nullable()->after('test_client_version');
            $table->string('live_client_version', 20)->nullable()->after('live_webhook_secret');
            $table->string('live_webhook_username', 120)->nullable()->after('live_client_version');
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateway_settings', function (Blueprint $table) {
            $table->dropColumn(['test_client_version', 'test_webhook_username', 'live_client_version', 'live_webhook_username']);
        });
    }
};
