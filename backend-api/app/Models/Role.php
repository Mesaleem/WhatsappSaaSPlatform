<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * 2026-12-02 - Spatie's role plus client roles. A row with `account_id` is a role one client made for its own
 * team (Team → Roles): its `name` is internal and unique ("acct12-r-<random>"), `label` is what people see.
 * A row without `account_id` is a built-in role (admin, user, agent, ...), shared by every client; a client edits
 * one for its own team through a copy with `base_role` set (App\Support\RoleOverrides).
 */
class Role extends SpatieRole
{
    public const CLIENT_PREFIX = 'acct';

    protected function casts(): array
    {
        return ['account_id' => 'integer'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function scopeBuiltIn(Builder $query): Builder
    {
        return $query->whereNull('account_id');
    }

    public function scopeOfAccount(Builder $query, int $accountId): Builder
    {
        return $query->where('account_id', $accountId);
    }

    /** A client's own custom role (not its edited copy of a built-in role). */
    public function scopeCustom(Builder $query): Builder
    {
        return $query->whereNotNull('account_id')->whereNull('base_role');
    }

    /** A client's edited copy of a built-in role (App\Support\RoleOverrides). */
    public function isOverride(): bool
    {
        return $this->account_id !== null && $this->base_role !== null;
    }

    public function isClientRole(): bool
    {
        return $this->account_id !== null;
    }

    /** What people see: the client's own label, or the built-in name made readable ("social_marketer" → "Social marketer"). */
    public function displayName(): string
    {
        return $this->label ?: ucfirst(str_replace('_', ' ', (string) $this->name));
    }
}
