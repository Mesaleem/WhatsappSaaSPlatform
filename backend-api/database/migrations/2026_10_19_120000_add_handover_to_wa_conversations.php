<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Journey "Human Handover" node (2026-10-19): a conversation handed to a person. While
 * handover_at is set (and recent -- WhatsAppInbox::HANDOVER_HOURS) the chatbot and journeys stay
 * quiet for that customer; the Inbox shows "Needs an agent" until someone resolves it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->timestamp('handover_at')->nullable()->after('unread_count');
            $table->string('handover_note', 500)->nullable()->after('handover_at');
        });
    }

    public function down(): void
    {
        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->dropColumn(['handover_at', 'handover_note']);
        });
    }
};
