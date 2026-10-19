<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Education announcements (2026-10-19): a holiday, a timing change, notes (with a file) or any notice,
 * sent to the parents and / or students of chosen classes / batches, and optionally posted in a
 * WhatsApp group. Each message is an education_alerts row (type `announcement`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('education_announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('audience', 20);
            $table->json('group_ids')->nullable();
            $table->text('message');
            $table->string('media_url', 1000)->nullable();
            $table->string('media_type', 20)->nullable();
            $table->string('media_name', 255)->nullable();
            $table->unsignedBigInteger('contact_group_id')->nullable();
            $table->string('status', 20)->default('queued');
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->string('group_post_status', 40)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('education_announcements');
    }
};
