<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lead routing for one account (QA fixes, 2026-10-14). See the crm_lead_settings migration. */
class CrmLeadSetting extends Model
{
    public const ASSIGN_MODES = ['none', 'owner', 'round_robin'];

    protected $fillable = [
        'account_id', 'assign_mode', 'notify_assignee', 'whatsapp_inbound_leads', 'whatsapp_alert',
        'whatsapp_alert_number', 'last_assigned_user_id', 'meta_alert_phone', 'meta_email_enabled', 'meta_alert_email',
    ];

    public function metaEmail(Account $account): ?string
    {
        return $this->meta_email_enabled ? ($this->meta_alert_email ?: $account->owner?->email) : null;
    }

    protected function casts(): array
    {
        return [
            'notify_assignee' => 'boolean',
            'whatsapp_inbound_leads' => 'boolean',
            'whatsapp_alert' => 'boolean',
            'meta_email_enabled' => 'boolean',
            'last_assigned_user_id' => 'integer',
        ];
    }

    public static function for(int $accountId): self
    {
        return self::query()->firstOrNew(['account_id' => $accountId], [
            'assign_mode' => 'none',
            'notify_assignee' => true,
            'whatsapp_inbound_leads' => false,
            'whatsapp_alert' => true,
            'whatsapp_alert_number' => null,
        ]);
    }
}
