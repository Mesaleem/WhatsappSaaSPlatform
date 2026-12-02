<?php

namespace App\Models\Education;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A notice to classes / batches (2026-10-19): holiday, timing change, notes or general. 2026-12-02: also
 * homework (subject + due date) and a class's timetable (sent from Batches → Timetable).
 */
class EducationAnnouncement extends Model
{
    public const KINDS = ['holiday', 'timing', 'notes', 'general', 'homework', 'timetable'];

    /** Kinds staff pick in the announcement / homework form (a timetable is sent from its own screen). */
    public const FORM_KINDS = ['holiday', 'timing', 'notes', 'general', 'homework'];

    public const AUDIENCES = ['parents', 'students', 'both'];

    protected $table = 'education_announcements';

    protected $fillable = ['account_id', 'kind', 'audience', 'group_ids', 'message', 'media_url', 'media_type', 'media_name', 'contact_group_id', 'status', 'sent_count', 'failed_count', 'group_post_status', 'created_by_user_id', 'sent_at', 'subject', 'due_date'];

    protected function casts(): array
    {
        return ['group_ids' => 'array', 'sent_at' => 'datetime', 'due_date' => 'date:Y-m-d'];
    }

    public function scopeForAccount(Builder $query, int $accountId): Builder
    {
        return $query->where('account_id', $accountId);
    }
}
