<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Global journey variables (owner request 2026-10-18, like Connexxa): declared once per client,
 * offered in every journey (local variables stay inside each journey's graph_data).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journey_global_variables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
            $table->string('name', 64);
            // string, number, boolean, date, json, list, dictionary
            $table->string('data_type', 16);
            $table->text('default_value')->nullable();
            $table->timestamps();
            $table->unique(['account_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journey_global_variables');
    }
};
