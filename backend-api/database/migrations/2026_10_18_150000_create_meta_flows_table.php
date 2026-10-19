<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meta WhatsApp Flows (owner request 2026-10-18, like Connexxa): forms that open inside WhatsApp,
 * built from Flow JSON (written by hand or by AI), created and published on the client's own WhatsApp
 * Business Account, and sent from a journey's Flow node. Meta plans only. Not to be confused with
 * `whatsapp_flows`, which holds WapHub's journeys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_flows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
            $table->string('name', 50);
            // Meta categories: SIGN_UP, SIGN_IN, APPOINTMENT_BOOKING, LEAD_GENERATION, CONTACT_US,
            // CUSTOMER_SUPPORT, SURVEY, OTHER.
            $table->json('categories');
            $table->longText('flow_json');
            // The screen a journey opens the flow on (the first screen of the JSON).
            $table->string('first_screen', 80)->nullable();
            $table->string('endpoint_uri', 500)->nullable();
            // Meta's id once created on the WhatsApp Business Account.
            $table->string('meta_flow_id', 40)->nullable()->index();
            // draft (local or on Meta, editable) -> published (live, read-only) -> deprecated.
            $table->string('status', 20)->default('draft');
            // Meta's validation errors from the last upload (null = never uploaded, [] = valid).
            $table->json('meta_validation_errors')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['account_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_flows');
    }
};
