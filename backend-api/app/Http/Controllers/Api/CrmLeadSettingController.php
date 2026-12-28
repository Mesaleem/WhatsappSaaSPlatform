<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\CrmLeadSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * QA fixes (2026-10-14) — lead routing settings (CRM Sales Settings page).
 *
 *   GET /api/crm/lead-settings
 *   PUT /api/crm/lead-settings  { assign_mode, notify_assignee, whatsapp_inbound_leads, whatsapp_alert?, whatsapp_alert_number? }
 */
class CrmLeadSettingController extends Controller
{
    use ResolvesTenantAccount;

    public function show(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client account first (pass ?account_id=).');

        return response()->json(['data' => $this->present(CrmLeadSetting::for($account->id), $request)]);
    }

    public function update(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client account first (pass ?account_id=).');
        if ($request->hasAny(['meta_alert_phone', 'meta_email_enabled', 'meta_alert_email'])) {
            abort_unless($this->canManageFormAlerts($request), 403);
        }
        $data = $request->validate([
            'assign_mode' => ['required', Rule::in(CrmLeadSetting::ASSIGN_MODES)],
            'notify_assignee' => ['required', 'boolean'],
            'meta_alert_phone' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]+$/',
                function ($attribute, $value, $fail) {
                    if (!preg_match('/^[1-9]\d{7,14}$/', \App\Support\PhoneNumberNormalizer::normalize($value))) {
                        $fail('Enter a valid WhatsApp number including the country code.');
                    }
                }],
            'meta_email_enabled' => ['sometimes', 'boolean'],
            'meta_alert_email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:254'],
            'whatsapp_inbound_leads' => ['required', 'boolean'],
            // New-lead WhatsApp alert (2026-12-02). Optional so an older client keeps working.
            'whatsapp_alert' => ['sometimes', 'boolean'],
            'whatsapp_alert_number' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{8,20}$/'],
        ]);
        if (array_key_exists('whatsapp_alert_number', $data)) {
            $data['whatsapp_alert_number'] = trim((string) $data['whatsapp_alert_number']) ?: null;
        }

        $settings = CrmLeadSetting::for($account->id);
        $settings->fill($data);
        if (($data['meta_email_enabled'] ?? false) && !$settings->metaEmail($account)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['meta_alert_email' => 'Enter a client email. This account has no owner email.']);
        }
        $settings->save();

        return response()->json(['message' => 'Lead settings saved.', 'data' => $this->present($settings, $request)]);
    }

    private function canManageFormAlerts(Request $request): bool
    {
        return $request->user()->isSuperAdmin() || $request->user()->can('manage-social-leads');
    }

    /** @return array<string, mixed> */
    private function present(CrmLeadSetting $s, Request $request): array
    {
        return [
            'assign_mode' => $s->assign_mode ?? 'none',
            'notify_assignee' => (bool) ($s->notify_assignee ?? true),
            'whatsapp_inbound_leads' => (bool) ($s->whatsapp_inbound_leads ?? false),
            'whatsapp_alert' => (bool) ($s->whatsapp_alert ?? true),
            'whatsapp_alert_number' => $s->whatsapp_alert_number,
            ...($this->canManageFormAlerts($request) ? [
                'meta_alert_phone' => $s->meta_alert_phone,
                'meta_email_enabled' => (bool) $s->meta_email_enabled,
                'meta_alert_email' => $s->meta_alert_email,
            ] : []),
        ];
    }
}
