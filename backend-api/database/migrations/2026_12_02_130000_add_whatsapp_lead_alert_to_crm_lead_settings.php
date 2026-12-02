<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * New-lead WhatsApp alert (owner request 2026-12-02). When a lead arrives, the assigned
 * person (their profile phone), else this alert number, else the account's main phone,
 * gets a WhatsApp message with the lead's details, sent over the account's QR number.
 *
 *   whatsapp_alert         on by default.
 *   whatsapp_alert_number  optional; blank = the account's primary_phone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_lead_settings', function (Blueprint $table) {
            $table->boolean('whatsapp_alert')->default(true)->after('whatsapp_inbound_leads');
            $table->string('whatsapp_alert_number', 32)->nullable()->after('whatsapp_alert');
        });
    }

    public function down(): void
    {
        Schema::table('crm_lead_settings', function (Blueprint $table) {
            $table->dropColumn(['whatsapp_alert', 'whatsapp_alert_number']);
        });
    }
};
