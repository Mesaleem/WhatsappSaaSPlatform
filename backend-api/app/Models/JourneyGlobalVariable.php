<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A client's global journey variable (2026-10-18) — offered in every journey of the account. */
class JourneyGlobalVariable extends Model
{
    public const TYPES = ['string', 'number', 'boolean', 'date', 'json', 'list', 'dictionary'];

    protected $fillable = ['account_id', 'name', 'data_type', 'default_value'];

    protected function casts(): array
    {
        return ['account_id' => 'integer'];
    }
}
