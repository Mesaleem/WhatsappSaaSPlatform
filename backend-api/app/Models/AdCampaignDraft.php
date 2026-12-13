<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 2026-12-13: a paid-ad launch form saved to finish and launch later.
 * `form` is the frontend's form state as the user left it; it is never sent
 * to Meta directly — launching goes through POST /social/ads/launch.
 */
class AdCampaignDraft extends Model
{
    /** Drafts one account may keep. */
    public const MAX_PER_ACCOUNT = 50;

    /** Largest stored form (JSON bytes). */
    public const MAX_FORM_BYTES = 65535;

    protected $fillable = [
        'account_id',
        'created_by_user_id',
        'name',
        'form',
        'last_error',
        'last_error_at',
    ];

    protected function casts(): array
    {
        return [
            'form' => 'array',
            'last_error_at' => 'datetime',
        ];
    }

    public function scopeForAccount(Builder $query, int $accountId): Builder
    {
        return $query->where('account_id', $accountId);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
