<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An account's prepaid message balance (milli-rupees) and its free service count this month. */
class MessageWallet extends Model
{
    protected $fillable = ['account_id', 'balance_milli', 'free_month', 'free_service_used'];

    protected function casts(): array
    {
        return ['balance_milli' => 'integer', 'free_service_used' => 'integer'];
    }

    public function account(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
