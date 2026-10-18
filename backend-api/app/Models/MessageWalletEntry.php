<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One movement of a message wallet: a recharge, a per-message charge or a Super Admin adjustment. */
class MessageWalletEntry extends Model
{
    public const TYPE_RECHARGE = 'recharge';

    public const TYPE_CHARGE = 'charge';

    public const TYPE_ADJUST = 'adjust';

    protected $fillable = [
        'account_id', 'type', 'amount_milli', 'balance_after_milli', 'category',
        'dispatch_log_id', 'invoice_id', 'note', 'created_by_user_id',
    ];

    protected function casts(): array
    {
        return ['amount_milli' => 'integer', 'balance_after_milli' => 'integer'];
    }
}
