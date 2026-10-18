<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One message in a support ticket's conversation: from the customer or the support team. */
class SupportTicketReply extends Model
{
    public const CUSTOMER = 'customer';

    public const SUPPORT = 'support';

    protected $fillable = ['support_ticket_id', 'author_type', 'user_id', 'author_name', 'body'];

    protected function casts(): array
    {
        return ['support_ticket_id' => 'integer', 'user_id' => 'integer'];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }
}
