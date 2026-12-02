<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Education phase 2 (owner request 2026-12-02).
 *
 *   education_announcements.subject / due_date   homework (kind = homework) is sent through the
 *                                                announcement pipeline; these two are its extra fields.
 *   education_timetable_slots                    a class / batch's weekly timetable: day 1 (Mon) – 7 (Sun),
 *                                                start / end "HH:MM", subject, teacher, room. Composite FK
 *                                                (group_id, account_id) like the other education tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('education_announcements', function (Blueprint $table) {
            $table->string('subject', 120)->nullable();
            $table->date('due_date')->nullable();
            $table->index(['account_id', 'kind'], 'education_announcements_account_kind_index');
        });

        Schema::create('education_timetable_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('group_id');
            $table->unsignedTinyInteger('day_of_week');
            $table->string('start_time', 5);
            $table->string('end_time', 5);
            $table->string('subject', 120);
            $table->string('teacher', 120)->nullable();
            $table->string('room', 60)->nullable();
            $table->timestamps();

            $table->index(['group_id', 'day_of_week', 'start_time'], 'education_timetable_slots_group_day_index');
            $table->foreign(['group_id', 'account_id'], 'education_timetable_slots_group_account_foreign')
                ->references(['id', 'account_id'])->on('education_groups')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('education_timetable_slots');
        Schema::table('education_announcements', function (Blueprint $table) {
            $table->dropIndex('education_announcements_account_kind_index');
            $table->dropColumn(['subject', 'due_date']);
        });
    }
};
