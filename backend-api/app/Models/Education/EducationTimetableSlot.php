<?php

namespace App\Models\Education;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** One period in a class / batch's weekly timetable (2026-12-02). day_of_week: 1 = Monday … 7 = Sunday. */
class EducationTimetableSlot extends Model
{
    public const DAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    protected $table = 'education_timetable_slots';

    protected $fillable = ['account_id', 'group_id', 'day_of_week', 'start_time', 'end_time', 'subject', 'teacher', 'room'];

    protected function casts(): array
    {
        return ['account_id' => 'integer', 'group_id' => 'integer', 'day_of_week' => 'integer'];
    }

    public function scopeForAccount(Builder $query, int $accountId): Builder
    {
        return $query->where('account_id', $accountId);
    }
}
