<?php

namespace App\Http\Controllers\Api\Industry;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Education\EducationAlert;
use App\Models\MessageTemplate;
use App\Services\Education\EducationAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Education → Alerts (2026-10-19): which WhatsApp alerts go to parents, their message or Meta
 * template, and the log of every alert sent.
 *
 *   GET|PUT /industry/education/alerts/settings     GET /industry/education/alerts
 */
class EducationAlertController extends Controller
{
    use ResolvesTenantAccount;

    public function __construct(private readonly EducationAlertService $alerts)
    {
    }

    public function settings(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);

        return response()->json([
            'data' => $this->alerts->settings($account),
            'placeholders' => EducationAlertService::PLACEHOLDERS,
            'engine_type' => $account->currentSubscription?->engine_type,
        ]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $rules = [];
        foreach (array_keys(EducationAlertService::DEFAULTS) as $type) {
            $rules["{$type}.enabled"] = ['sometimes', 'boolean'];
            $rules["{$type}.message"] = ['sometimes', 'string', 'min:5', 'max:1000'];
            $rules["{$type}.template_id"] = ['sometimes', 'nullable', 'integer'];
        }
        $rules['absent.include_late'] = ['sometimes', 'boolean'];
        $rules['fee_reminder.days_before'] = ['sometimes', 'integer', 'min:0', 'max:30'];
        $rules['fee_reminder.on_due_date'] = ['sometimes', 'boolean'];
        $rules['fee_reminder.overdue_after_days'] = ['sometimes', 'integer', 'min:0', 'max:60'];
        $rules['exam_reminder.days_before'] = ['sometimes', 'integer', 'min:0', 'max:7'];
        foreach (['weekly', 'monthly', 'quarterly'] as $period) {
            $rules["attendance_report.{$period}"] = ['sometimes', 'boolean'];
        }
        $data = $request->validate($rules);

        // A template must be one of this account's approved ones (never another tenant's).
        foreach ($data as $type => $cfg) {
            if (! empty($cfg['template_id'])) {
                $ok = MessageTemplate::query()->where('id', $cfg['template_id'])->where('status', 'approved')
                    ->where(fn ($q) => $q->where('account_id', $account->id)->orWhereNull('account_id'))->exists();
                abort_unless($ok, 422, 'Choose one of your approved templates.');
            }
        }

        return response()->json(['message' => 'Alert settings saved.', 'data' => $this->alerts->saveSettings($account, $data)]);
    }

    /** "Send report now": the attendance + test report for a chosen period, to every parent. */
    public function reportNow(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $data = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from', 'before_or_equal:today']]);
        $from = \Illuminate\Support\Carbon::parse($data['from']);
        $to = \Illuminate\Support\Carbon::parse($data['to']);
        \App\Jobs\SendEducationAlertsJob::dispatch('report', (int) $account->id, ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'label' => $from->format('d M').' – '.$to->format('d M Y')]);

        return response()->json(['message' => 'Sending the report to parents on WhatsApp.'], 202);
    }

    public function index(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(EducationAlert::TYPES)],
            'status' => ['nullable', Rule::in(['sent', 'failed', 'sending'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = EducationAlert::query()->where('education_alerts.account_id', $account->id)
            ->when($filters['type'] ?? null, fn ($q, $t) => $q->where('education_alerts.type', $t))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('education_alerts.status', $s))
            ->leftJoin('education_students', 'education_students.id', '=', 'education_alerts.student_id')
            ->leftJoin('contacts as s', 's.id', '=', 'education_students.contact_id')
            ->leftJoin('contacts as g', 'g.id', '=', 'education_alerts.contact_id')
            ->orderByDesc('education_alerts.id')
            ->select(['education_alerts.id', 'education_alerts.type', 'education_alerts.status', 'education_alerts.error', 'education_alerts.message_preview',
                'education_alerts.phone_number', 'education_alerts.created_at', 's.name as student_name', 'g.name as guardian_name'])
            ->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json($page);
    }
}
