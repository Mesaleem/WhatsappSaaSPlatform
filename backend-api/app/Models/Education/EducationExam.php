<?php

namespace App\Models\Education;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A test of one class / batch (2026-10-19). */
class EducationExam extends Model
{
    protected $table = 'education_exams';

    protected $fillable = ['account_id', 'group_id', 'name', 'subject', 'exam_date', 'max_marks', 'results_sent_at'];

    protected function casts(): array
    {
        return ['exam_date' => 'date', 'max_marks' => 'decimal:2', 'results_sent_at' => 'datetime'];
    }

    public function scopeForAccount(Builder $query, int $accountId): Builder
    {
        return $query->where('account_id', $accountId);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(EducationGroup::class, 'group_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(EducationExamResult::class, 'exam_id');
    }
}
