<?php

namespace App\Models\Education;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One student's marks in a test (2026-10-19). */
class EducationExamResult extends Model
{
    protected $table = 'education_exam_results';

    protected $fillable = ['account_id', 'exam_id', 'student_id', 'marks', 'absent', 'remarks'];

    protected function casts(): array
    {
        return ['marks' => 'decimal:2', 'absent' => 'boolean'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(EducationStudent::class, 'student_id');
    }
}
