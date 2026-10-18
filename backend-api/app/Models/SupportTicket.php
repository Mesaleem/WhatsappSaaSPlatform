<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer complaint / support request (owner request 2026-10-18), raised from the website
 * chatbot or the dashboard. Status: open (waiting for support -- also after the customer
 * replies) -> in_progress -> resolved -> closed. Tracked publicly by `code` + email.
 * See SupportTicketController.
 */
class SupportTicket extends Model
{
    /** @var list<string> */
    public const STATUSES = ['open', 'in_progress', 'resolved', 'closed'];

    /** @var array<string, string> category => what the customer reads */
    public const CATEGORIES = [
        'whatsapp' => 'WhatsApp connection or sending',
        'billing' => 'Billing, plans or payments',
        'account' => 'Login or account',
        'technical' => 'Something is not working',
        'sales' => 'Plans and pricing question',
        'other' => 'Something else',
    ];

    /** @var list<string> */
    public const SOURCES = ['website_chat', 'dashboard'];

    protected $fillable = [
        'code', 'account_id', 'user_id', 'name', 'email', 'phone', 'category', 'subject', 'description',
        'status', 'source', 'last_reply_at', 'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'account_id' => 'integer', 'user_id' => 'integer',
            'last_reply_at' => 'datetime', 'resolved_at' => 'datetime',
        ];
    }

    /** A new complaint ID: "WH-" and 6 letters/digits that cannot be misread (no 0/O, 1/I/L). */
    public static function newCode(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        do {
            $code = 'WH-';
            for ($i = 0; $i < 6; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (self::query()->where('code', $code)->exists());

        return $code;
    }

    public function replies(): HasMany
    {
        return $this->hasMany(SupportTicketReply::class)->orderBy('id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** What the customer sees: no account or user ids. */
    public function toPublicArray(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'category' => $this->category,
            'category_label' => self::CATEGORIES[$this->category] ?? $this->category,
            'subject' => $this->subject,
            'description' => $this->description,
            'status' => $this->status,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'replies' => $this->replies->map(fn (SupportTicketReply $r) => [
                'id' => $r->id,
                'author_type' => $r->author_type,
                'author_name' => $r->author_type === SupportTicketReply::SUPPORT ? 'Support team' : $r->author_name,
                'body' => $r->body,
                'created_at' => $r->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
