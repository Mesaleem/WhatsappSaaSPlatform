<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admission enquiries (owner request 2026-12-02).
 *
 *   enquiry_token       the institute's public enquiry form link (/enquiry/{token}); created when the
 *                       Settings page first shows it.
 *   enquiry_auto_reply  thank the parent on WhatsApp (QR) right after a form enquiry. On by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('education_settings', function (Blueprint $table) {
            $table->string('enquiry_token', 48)->nullable()->unique();
            $table->boolean('enquiry_auto_reply')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('education_settings', function (Blueprint $table) {
            $table->dropUnique(['enquiry_token']);
            $table->dropColumn(['enquiry_token', 'enquiry_auto_reply']);
        });
    }
};
