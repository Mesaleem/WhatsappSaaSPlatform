<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_commissions', function (Blueprint $table) {
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
        });

        Schema::create('client_monthly_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->char('month', 7);
            $table->decimal('amount', 14, 2);
            $table->unsignedBigInteger('entered_by_user_id');
            $table->timestamps();
            $table->unique(['account_id', 'month']);
        });

        Schema::create('external_meta_ads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_account_id')->constrained()->cascadeOnDelete();
            $table->string('meta_ad_id', 64);
            $table->string('meta_campaign_id', 64);
            $table->string('campaign_name');
            $table->string('ad_name');
            $table->string('delivery', 64);
            $table->timestamps();
            $table->unique(['account_id', 'meta_ad_id']);
        });

        Schema::create('meta_creative_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_account_id')->constrained()->cascadeOnDelete();
            $table->char('fingerprint', 64)->unique();
            $table->string('study_id', 64)->nullable();
            $table->string('status', 32);
            $table->unsignedBigInteger('requested_by');
            $table->json('settings');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_creative_tests');
        Schema::dropIfExists('external_meta_ads');
        Schema::dropIfExists('client_monthly_costs');
        Schema::table('agent_commissions', function (Blueprint $table) {
            $table->dropColumn(['reviewed_by_user_id', 'reviewed_at', 'review_note']);
        });
    }
};
