<?php

namespace App\Models\Education;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A notice to classes / batches (2026-10-19): holiday, timing change, notes or general. */
class EducationAnnouncement extends Model
{
    public const KINDS = ['holiday', 'timing', 'notes', 'general'];

    public const AUDIENCES = ['parents', 'students', 'both'];

    protected $table = 'education_announcements';

    protected $fillable = ['account_id', 'kind', 'audience', 'group_ids', 'message', 'media_url', 'media_type', 'media_name', 'contact_group_id', 'status', 'sent_count', 'failed_count', 'group_post_status', 'created_by_user_id', 'sent_at'];

    protected function casts(): array
    {
        return ['group_ids' => 'array', 'sent_at' => 'datetime'];
    }

    public function scopeForAccount(Builder $query, int $accountId): Builder
    {
        return $query->where('account_id', $accountId);
    }
}
