<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Education: WhatsApp alerts to parents + tests and results (2026-10-19, owner request).
 *
 *  - education_alert_settings: per account, which alerts are on and their message / Meta template.
 *  - education_alerts:         every alert sent (or refused / failed) — one row per parent per event;
 *                              unique (account, dedupe_key, contact) so an event never alerts a parent twice.
 *  - education_exams + education_exam_results: a test of one class / batch and each student's marks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('education_alert_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('settings');
            $table->timestamps();
        });

        Schema::create('education_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30);
            $table->string('dedupe_key', 120);
            $table->unsignedBigInteger('student_id')->nullable();
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('phone_number', 32);
            $table->string('status', 20);
            $table->string('error', 500)->nullable();
            $table->string('message_preview', 500)->nullable();
            $table->unsignedBigInteger('dispatch_log_id')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'dedupe_key', 'contact_id'], 'education_alerts_once');
            $table->index(['account_id', 'created_at']);
        });

        Schema::create('education_exams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('group_id')->constrained('education_groups')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('subject', 80)->nullable();
            $table->date('exam_date');
            $table->decimal('max_marks', 8, 2);
            $table->timestamp('results_sent_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'exam_date']);
        });

        Schema::create('education_exam_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained('education_exams')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('education_students')->cascadeOnDelete();
            $table->decimal('marks', 8, 2)->nullable();
            $table->boolean('absent')->default(false);
            $table->string('remarks', 255)->nullable();
            $table->timestamps();

            $table->unique(['exam_id', 'student_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('education_exam_results');
        Schema::dropIfExists('education_exams');
        Schema::dropIfExists('education_alerts');
        Schema::dropIfExists('education_alert_settings');
    }
};
