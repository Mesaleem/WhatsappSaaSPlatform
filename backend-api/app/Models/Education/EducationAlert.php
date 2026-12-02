<?php

namespace App\Models\Education;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** One WhatsApp alert to a parent (2026-10-19): absent, fee reminder, fee paid or test result. */
class EducationAlert extends Model
{
    public const TYPES = ['absent', 'late', 'fee_reminder', 'fee_paid', 'test_result', 'attendance_report', 'announcement', 'exam_reminder'];

    protected $table = 'education_alerts';

    protected $fillable = ['account_id', 'type', 'dedupe_key', 'student_id', 'contact_id', 'phone_number', 'status', 'error', 'message_preview', 'dispatch_log_id'];

    public function scopeForAccount(Builder $query, int $accountId): Builder
    {
        return $query->where('account_id', $accountId);
    }
}
