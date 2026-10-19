<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A Meta WhatsApp Flow (an in-chat form) of one client (2026-10-18). See MetaFlowController and
 * MetaFlowService. Not a journey -- journeys are WhatsAppFlow.
 */
class MetaFlow extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_DEPRECATED = 'deprecated';

    /** Meta's Flow categories. */
    public const CATEGORIES = ['SIGN_UP', 'SIGN_IN', 'APPOINTMENT_BOOKING', 'LEAD_GENERATION', 'CONTACT_US', 'CUSTOMER_SUPPORT', 'SURVEY', 'OTHER'];

    protected $fillable = [
        'account_id', 'name', 'categories', 'flow_json', 'first_screen', 'endpoint_uri', 'meta_flow_id', 'status',
        'meta_validation_errors', 'synced_at', 'published_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'account_id' => 'integer',
            'categories' => 'array',
            'meta_validation_errors' => 'array',
            'synced_at' => 'datetime',
            'published_at' => 'datetime',
            'created_by' => 'integer',
        ];
    }

    public function scopeForAccount(Builder $query, int $accountId): Builder
    {
        return $query->where('account_id', $accountId);
    }

    public function isEditable(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }
}
