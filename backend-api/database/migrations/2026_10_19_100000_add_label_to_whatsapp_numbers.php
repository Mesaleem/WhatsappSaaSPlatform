<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Channels (owner request 2026-10-18, like Connexxa): a client names each WhatsApp number
 * ("Sales", "Support line") -- an internal label only, changeable any time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_numbers', function (Blueprint $table) {
            $table->string('label', 60)->nullable()->after('phone_number');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_numbers', function (Blueprint $table) {
            $table->dropColumn('label');
        });
    }
};
