<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-13 (owner: "draft button ... publish next time when I get issue"):
 * a paid-ad launch form saved as a draft, to finish and launch later.
 *
 * `form` is the launch form exactly as the user left it (an opaque JSON blob
 * the frontend restores); nothing here reaches Meta until the user launches it
 * through the normal POST /social/ads/launch with all its checks. A draft that
 * launches successfully is deleted. `last_error` keeps why the last launch
 * from this draft failed.
 *
 * New table only (additive, reversible).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_campaign_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 255);
            $table->json('form');
            $table->string('last_error', 500)->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_campaign_drafts');
    }
};
