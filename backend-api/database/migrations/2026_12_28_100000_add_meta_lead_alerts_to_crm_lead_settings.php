<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_lead_settings', function (Blueprint $table) {
            $table->string('meta_alert_phone', 32)->nullable();
            $table->boolean('meta_email_enabled')->default(false);
            $table->string('meta_alert_email', 254)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('crm_lead_settings', function (Blueprint $table) {
            $table->dropColumn(['meta_alert_phone', 'meta_email_enabled', 'meta_alert_email']);
        });
    }
};
