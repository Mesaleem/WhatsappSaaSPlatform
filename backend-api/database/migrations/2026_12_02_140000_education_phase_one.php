<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Education phase 1 (owner request 2026-12-02).
 *
 *  - education_settings: per account — what kind of institute it is (tuition | coaching | school |
 *    college; the app's words follow it: Batch / Class / Course) and how parents pay (UPI ID + payee
 *    name on the fee page, a note printed on receipts).
 *  - collection_charge_assignments.public_token: the unguessable link of one fee's page for parents
 *    (amount due, pay by UPI, download receipts). Created the first time a link is needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('education_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('institution_type', 20)->default('tuition');
            $table->string('upi_id', 100)->nullable();
            $table->string('upi_name', 100)->nullable();
            $table->string('receipt_note', 300)->nullable();
            $table->timestamps();
        });

        Schema::table('collection_charge_assignments', function (Blueprint $table) {
            $table->string('public_token', 48)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('collection_charge_assignments', function (Blueprint $table) {
            $table->dropUnique(['public_token']);
            $table->dropColumn('public_token');
        });
        Schema::dropIfExists('education_settings');
    }
};
