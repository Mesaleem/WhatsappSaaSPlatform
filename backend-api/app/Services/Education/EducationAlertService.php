<?php

namespace App\Services\Education;

use App\Models\Account;
use App\Models\Collections\CollectionChargeAssignment;
use App\Models\Collections\CollectionChargeItem;
use App\Models\Collections\CollectionPayment;
use App\Models\Education\EducationAlert;
use App\Models\Education\EducationAlertSetting;
use App\Models\Education\EducationExam;
use App\Models\Education\EducationGroup;
use App\Models\Education\EducationStudent;
use App\Services\Templates\TemplateMessageDispatcher;
use App\Services\WhatsApp\DirectMessageDispatcher;
use App\Support\PhoneNumberNormalizer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Education: WhatsApp alerts to parents (2026-10-19, owner request).
 *
 *   absent / late  — when attendance is saved, to each parent / guardian of a student marked absent
 *                    (and late, when switched on), once per student per day.
 *   fee_reminder   — daily (education:fee-reminders): N days before the due date, on the due date, and
 *                    N days after it while something is still owed; once per fee per stage.
 *   fee_paid       — when a payment is recorded: amount, fee and the balance left; once per payment.
 *   test_result    — when the school presses "Send results" on a test: marks out of max; once per student.
 *   exam_reminder  — daily (education:exam-reminders): N days before a test, to the parents of its class
 *                    / batch (2026-12-02); once per test per student.
 *
 * 2026-12-02: fee messages carry {pay_link} (the parents' fee page: balance, pay by UPI, receipts) and
 * the fee-paid message {receipt_link} (the payment's PDF receipt) — see EducationFeeLinks.
 *
 * Every alert goes to the student's linked parents / guardians through the existing send path
 * (quota, logs, inbox, QR or Meta engine), with source `education`. A message can be plain text with
 * {placeholders} (QR numbers; on the Meta API plain text only reaches a parent who wrote in the last
 * 24 h) or an approved template (needed on the Meta API), which gets the same values as variables.
 * Each attempt is one education_alerts row; its unique (account, dedupe_key, contact) claim means a
 * re-saved sheet, a retried job or a second reminder run never messages a parent twice.
 *
 * All alerts are OFF until the school switches them on (Education → Alerts).
 */
class EducationAlertService
{
    public const DEFAULTS = [
        'absent' => [
            'enabled' => false,
            'include_late' => false,
            'template_id' => null,
            'message' => 'Dear {guardian_name}, {student_name} was marked {status} in {batch} on {date}. — {institute}',
        ],
        'fee_reminder' => [
            'enabled' => false,
            'days_before' => 3,
            'on_due_date' => true,
            'overdue_after_days' => 3,
            'template_id' => null,
            'message' => 'Dear {guardian_name}, {fee_name} of ₹{amount} for {student_name} is due on {due_date}. Pay or see details: {pay_link} — {institute}',
        ],
        'fee_paid' => [
            'enabled' => false,
            'template_id' => null,
            'message' => 'Dear {guardian_name}, we have received ₹{amount} towards {fee_name} for {student_name} on {date}. Balance: ₹{balance}. Receipt: {receipt_link} Thank you! — {institute}',
        ],
        'test_result' => [
            'enabled' => true,
            'template_id' => null,
            'message' => 'Dear {guardian_name}, {student_name} scored {marks}/{max_marks} in {exam_name} ({date}). {remarks} — {institute}',
        ],
        // 2026-12-02 — "test coming up", N days before the test date (0 = on the day).
        'exam_reminder' => [
            'enabled' => false,
            'days_before' => 1,
            'template_id' => null,
            'message' => 'Dear {guardian_name}, {student_name} has a test: {exam_name} {subject} on {date} (max marks {max_marks}). — {institute}',
        ],
        // Automatic attendance (+ test) report to parents: weekly on Monday, monthly on the 1st,
        // quarterly on 1 Jan / Apr / Jul / Oct — each for the period that just ended.
        'attendance_report' => [
            'enabled' => false,
            'weekly' => true,
            'monthly' => true,
            'quarterly' => false,
            'template_id' => null,
            'message' => 'Dear {guardian_name}, {student_name}\'s report for {period}: attendance {present}/{total} classes ({percentage}), absent {absent}, late {late}.{tests} — {institute}',
        ],
    ];

    /** Placeholders each alert can use, for the editor's help text. */
    public const PLACEHOLDERS = [
        'absent' => ['guardian_name', 'student_name', 'status', 'batch', 'date', 'institute'],
        'fee_reminder' => ['guardian_name', 'student_name', 'fee_name', 'amount', 'due_date', 'pay_link', 'institute'],
        'fee_paid' => ['guardian_name', 'student_name', 'fee_name', 'amount', 'balance', 'date', 'receipt_link', 'pay_link', 'institute'],
        'exam_reminder' => ['guardian_name', 'student_name', 'exam_name', 'subject', 'date', 'max_marks', 'batch', 'institute'],
        'test_result' => ['guardian_name', 'student_name', 'exam_name', 'subject', 'marks', 'max_marks', 'percentage', 'remarks', 'date', 'batch', 'institute'],
        'attendance_report' => ['guardian_name', 'student_name', 'period', 'present', 'absent', 'late', 'total', 'percentage', 'tests', 'institute'],
    ];

    public function __construct(private readonly EducationFeeService $fees, private readonly EducationFeeLinks $links)
    {
    }

    /** @return array<string, array<string, mixed>> */
    public function settings(Account $account): array
    {
        $saved = EducationAlertSetting::query()->where('account_id', $account->id)->value('settings');
        $saved = is_array($saved) ? $saved : (is_string($saved) ? (json_decode($saved, true) ?: []) : []);
        $out = [];
        foreach (self::DEFAULTS as $type => $default) {
            $out[$type] = array_merge($default, array_intersect_key((array) ($saved[$type] ?? []), $default));
        }

        return $out;
    }

    /** @param array<string, array<string, mixed>> $data */
    public function saveSettings(Account $account, array $data): array
    {
        $merged = $this->settings($account);
        foreach (self::DEFAULTS as $type => $default) {
            if (isset($data[$type]) && is_array($data[$type])) {
                $merged[$type] = array_merge($merged[$type], array_intersect_key($data[$type], $default));
            }
        }
        EducationAlertSetting::query()->updateOrCreate(['account_id' => $account->id], ['settings' => $merged]);

        return $merged;
    }

    // ------------------------------------------------------------------ triggers

    /**
     * After an attendance sheet is saved.
     *
     * @param  list<array{student_id: int|string, status: string}>  $records
     * @return array{sent: int, failed: int, skipped: int}
     */
    public function attendanceSaved(Account $account, EducationGroup $group, string $date, array $records): array
    {
        $cfg = $this->settings($account)['absent'];
        $count = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        if (! $cfg['enabled']) {
            return $count;
        }
        $statuses = $cfg['include_late'] ? ['absent', 'late'] : ['absent'];

        foreach ($records as $r) {
            if (! in_array($r['status'] ?? null, $statuses, true)) {
                continue;
            }
            $student = EducationStudent::query()->forAccount($account->id)->with(['contact', 'guardians.contact'])->find((int) $r['student_id']);
            if (! $student) {
                continue;
            }
            $vars = [
                'student_name' => (string) $student->contact?->name,
                'status' => $r['status'],
                'batch' => $group->name,
                'date' => Carbon::parse($date)->format('d M Y'),
            ];
            $this->add($count, $this->notifyGuardians($account, $student, $r['status'], "attendance:{$student->id}:{$date}", $cfg, $vars));
        }

        return $count;
    }

    /** After a fee payment is recorded. */
    public function paymentRecorded(Account $account, CollectionPayment $payment): array
    {
        $cfg = $this->settings($account)['fee_paid'];
        if (! $cfg['enabled']) {
            return ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        }
        $assignment = CollectionChargeAssignment::query()->forAccount($account->id)->with('item')->find($payment->charge_assignment_id);
        $student = $assignment ? $this->studentForContact($account, (int) $assignment->contact_id) : null;
        if (! $assignment || ! $student) {
            return ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        }
        $row = $this->fees->core()->present($account, $assignment);

        return $this->notifyGuardians($account, $student, 'fee_paid', "payment:{$payment->id}", $cfg, [
            'student_name' => (string) $student->contact?->name,
            'fee_name' => (string) ($row['charge_name'] ?? 'Fee'),
            'amount' => $this->money($payment->amount),
            'balance' => $this->money($row['outstanding'] ?? 0),
            'date' => Carbon::parse($payment->payment_date ?? now())->format('d M Y'),
            'receipt_link' => $this->links->receiptUrl($assignment, $payment),
            'pay_link' => $this->links->payUrl($assignment),
        ]);
    }

    /** Daily: reminders for every education fee still owed (education:fee-reminders). */
    public function sendFeeReminders(Account $account, ?Carbon $today = null): array
    {
        $cfg = $this->settings($account)['fee_reminder'];
        $count = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        if (! $cfg['enabled']) {
            return $count;
        }
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $stages = array_filter([
            'before' => (int) $cfg['days_before'] > 0 ? $today->copy()->addDays((int) $cfg['days_before'])->toDateString() : null,
            'due' => $cfg['on_due_date'] ? $today->toDateString() : null,
            'overdue' => (int) $cfg['overdue_after_days'] > 0 ? $today->copy()->subDays((int) $cfg['overdue_after_days'])->toDateString() : null,
        ]);
        if ($stages === []) {
            return $count;
        }

        $itemIds = CollectionChargeItem::query()->forAccount($account->id)->where('scope', EducationFeeService::SCOPE)->pluck('id');
        $assignments = CollectionChargeAssignment::query()->forAccount($account->id)->whereIn('charge_item_id', $itemIds)
            ->whereNull('cancelled_at')->whereIn('due_date', array_values($stages))->with('item')->get();

        foreach ($assignments as $assignment) {
            $row = $this->fees->core()->present($account, $assignment);
            if (in_array($row['status'], ['paid', 'cancelled'], true)) {
                continue;
            }
            $stage = array_search($assignment->due_date->toDateString(), $stages, true);
            $student = $this->studentForContact($account, (int) $assignment->contact_id);
            if (! $student || $stage === false) {
                continue;
            }
            $this->add($count, $this->notifyGuardians($account, $student, 'fee_reminder', "fee:{$assignment->id}:{$stage}", $cfg, [
                'student_name' => (string) $student->contact?->name,
                'fee_name' => (string) ($row['charge_name'] ?? 'Fee'),
                'amount' => $this->money($row['outstanding']),
                'due_date' => $assignment->due_date->format('d M Y'),
                'pay_link' => $this->links->payUrl($assignment),
            ]));
        }

        return $count;
    }

    /** "Send results" on a test: each student's marks to their parents. */
    public function sendExamResults(Account $account, EducationExam $exam): array
    {
        $cfg = $this->settings($account)['test_result'];
        $count = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $exam->loadMissing(['group', 'results.student.contact', 'results.student.guardians.contact']);

        foreach ($exam->results as $result) {
            $student = $result->student;
            if (! $student) {
                continue;
            }
            $max = (float) $exam->max_marks;
            $marks = $result->absent ? 'Absent' : $this->number($result->marks);
            $this->add($count, $this->notifyGuardians($account, $student, 'test_result', "exam:{$exam->id}:{$student->id}", $cfg, [
                'student_name' => (string) $student->contact?->name,
                'exam_name' => $exam->name,
                'subject' => (string) $exam->subject,
                'marks' => $marks,
                'max_marks' => $this->number($max),
                'percentage' => ! $result->absent && $max > 0 && $result->marks !== null ? round(((float) $result->marks / $max) * 100).'%' : '',
                'remarks' => (string) $result->remarks,
                'date' => $exam->exam_date->format('d M Y'),
                'batch' => (string) $exam->group?->name,
            ]));
        }
        $exam->forceFill(['results_sent_at' => now()])->save();

        return $count;
    }

    /** Daily (education:exam-reminders): parents of each student in a test's class / batch, N days before it. */
    public function sendExamReminders(Account $account, ?Carbon $today = null): array
    {
        $cfg = $this->settings($account)['exam_reminder'];
        $count = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        if (! $cfg['enabled']) {
            return $count;
        }
        $date = ($today ?? Carbon::today())->copy()->startOfDay()->addDays(max(0, (int) $cfg['days_before']))->toDateString();
        $exams = EducationExam::query()->forAccount($account->id)->whereDate('exam_date', $date)->whereNull('results_sent_at')
            ->with(['group.students' => fn ($q) => $q->where('education_students.status', 'active')->with(['contact', 'guardians.contact'])])->get();

        foreach ($exams as $exam) {
            foreach ($exam->group?->students ?? [] as $student) {
                $this->add($count, $this->notifyGuardians($account, $student, 'exam_reminder', "exam-reminder:{$exam->id}:{$student->id}", $cfg, [
                    'student_name' => (string) $student->contact?->name,
                    'exam_name' => $exam->name,
                    'subject' => (string) $exam->subject,
                    'date' => $exam->exam_date->format('d M Y'),
                    'max_marks' => $this->number($exam->max_marks),
                    'batch' => (string) $exam->group?->name,
                ]));
            }
        }

        return $count;
    }

    /**
     * Daily (education:attendance-reports): the weekly / monthly / quarterly report whose period
     * ended yesterday — attendance counts and the tests taken in that period — to every parent.
     */
    public function sendAttendanceReports(Account $account, ?Carbon $today = null): array
    {
        $cfg = $this->settings($account)['attendance_report'];
        $count = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        if (! $cfg['enabled']) {
            return $count;
        }
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $periods = [];
        if ($cfg['weekly'] && $today->isMonday()) {
            $periods['week'] = [$today->copy()->subWeek(), $today->copy()->subDay(), 'the week of '.$today->copy()->subWeek()->format('d M')];
        }
        if ($cfg['monthly'] && $today->day === 1) {
            $periods['month'] = [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subDay(), $today->copy()->subMonthNoOverflow()->format('F Y')];
        }
        if ($cfg['quarterly'] && $today->day === 1 && in_array($today->month, [1, 4, 7, 10], true)) {
            $from = $today->copy()->subMonthsNoOverflow(3)->startOfMonth();
            $periods['quarter'] = [$from, $today->copy()->subDay(), $from->format('M').' – '.$today->copy()->subDay()->format('M Y')];
        }

        foreach ($periods as $kind => [$from, $to, $label]) {
            $this->add($count, $this->reportsFor($account, $cfg, $kind, $from, $to, $label));
        }

        return $count;
    }

    /** The report for one period, to every active student's parents (also used by "Send report now"). */
    public function reportsFor(Account $account, array $cfg, string $kind, Carbon $from, Carbon $to, string $label): array
    {
        $count = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $students = EducationStudent::query()->forAccount($account->id)->where('status', 'active')->with(['contact', 'guardians.contact'])->get();
        $marks = \App\Models\Education\EducationAttendance::query()->where('account_id', $account->id)
            ->whereBetween('attendance_date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('student_id, status, COUNT(*) as n')->groupBy('student_id', 'status')->get()->groupBy('student_id');
        $results = \App\Models\Education\EducationExamResult::query()->where('education_exam_results.account_id', $account->id)
            ->join('education_exams', 'education_exams.id', '=', 'education_exam_results.exam_id')
            ->whereBetween('education_exams.exam_date', [$from->toDateString(), $to->toDateString()])
            ->get(['education_exam_results.student_id', 'education_exam_results.marks', 'education_exam_results.absent', 'education_exams.name', 'education_exams.max_marks'])->groupBy('student_id');

        foreach ($students as $student) {
            $c = ['present' => 0, 'absent' => 0, 'late' => 0];
            foreach ($marks->get($student->id, collect()) as $row) {
                $c[$row->status] = (int) $row->n;
            }
            $total = array_sum($c);
            $tests = $results->get($student->id, collect())->map(fn ($r) => $r->name.': '.($r->absent ? 'Absent' : $this->number($r->marks).'/'.$this->number($r->max_marks)))->implode(', ');
            if ($total === 0 && $tests === '') {
                continue; // nothing to report for this student in the period
            }
            $this->add($count, $this->notifyGuardians($account, $student, 'attendance_report', "report:{$kind}:{$from->toDateString()}:{$student->id}", $cfg, [
                'student_name' => (string) $student->contact?->name,
                'period' => $label,
                'present' => (string) ($c['present'] + $c['late']),
                'absent' => (string) $c['absent'],
                'late' => (string) $c['late'],
                'total' => (string) $total,
                'percentage' => $total > 0 ? round((($c['present'] + $c['late']) / $total) * 100).'%' : '—',
                'tests' => $tests !== '' ? ' Tests: '.$tests.'.' : '',
            ]));
        }

        return $count;
    }

    // ------------------------------------------------------------------ sending

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<string, string>  $vars
     * @return array{sent: int, failed: int, skipped: int}
     */
    private function notifyGuardians(Account $account, EducationStudent $student, string $type, string $dedupeKey, array $cfg, array $vars): array
    {
        $count = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $student->loadMissing(['guardians.contact', 'contact']);
        $vars['institute'] = (string) $account->company_name;

        foreach ($student->guardians as $link) {
            $contact = $link->contact;
            $phone = PhoneNumberNormalizer::normalize((string) $contact?->phone_number);
            if (! $contact || $phone === '') {
                continue;
            }
            $vars['guardian_name'] = (string) ($contact->name ?: 'Parent');
            $outcome = $this->deliver($account, $type, $dedupeKey, $student->id, (int) $contact->id, $phone, self::render((string) $cfg['message'], $vars), $cfg['template_id'] ?? null, $vars);
            $count[$outcome]++;
        }

        return $count;
    }

    /**
     * One message to one number, claimed once per (dedupe key, contact): returns sent | failed |
     * skipped (already sent for this event). Plain text, a media file with the text as caption, or an
     * approved template with $vars as its variables. Used by every alert, announcement and report.
     *
     * @param  array<string, string>  $vars
     * @param  array{type: string, url: string}|null  $media
     */
    public function deliver(Account $account, string $type, string $dedupeKey, ?int $studentId, ?int $contactId, string $phone, string $text, mixed $templateId, array $vars, ?array $media = null): string
    {
        // Claim first: a second run of the same event finds the row and sends nothing.
        try {
            $alert = EducationAlert::create([
                'account_id' => $account->id, 'type' => $type, 'dedupe_key' => mb_substr($dedupeKey, 0, 120),
                'student_id' => $studentId, 'contact_id' => $contactId, 'phone_number' => $phone,
                'status' => 'sending', 'message_preview' => mb_substr($text, 0, 500),
            ]);
        } catch (QueryException) {
            return 'skipped';
        }

        try {
            $result = match (true) {
                ! empty($templateId) => TemplateMessageDispatcher::dispatch($account->id, (int) $templateId, $phone, $vars, 'education'),
                $media !== null => DirectMessageDispatcher::dispatch($account->id, $phone, 'media', ['media_type' => $media['type'], 'url' => $media['url'], 'caption' => $text, 'filename' => $media['filename'] ?? null], 'education'),
                default => DirectMessageDispatcher::dispatch($account->id, $phone, 'text', ['body' => $text], 'education'),
            };
        } catch (Throwable $e) {
            Log::warning('Education alert failed.', ['account_id' => $account->id, 'type' => $type, 'error' => $e->getMessage()]);
            $result = ['status' => 'failed', 'message' => 'The message could not be sent.'];
        }

        $sent = ($result['status'] ?? null) === 'sent';
        $alert->forceFill([
            'status' => $sent ? 'sent' : 'failed',
            'error' => $sent ? null : mb_substr((string) ($result['message'] ?? $result['status'] ?? 'failed'), 0, 500),
            'dispatch_log_id' => $result['dispatch_log_id'] ?? null,
        ])->save();

        return $sent ? 'sent' : 'failed';
    }

    /** {placeholder} → value; unknown placeholders are left as they are so a typo is visible. */
    public static function render(string $message, array $vars): string
    {
        $text = (string) preg_replace_callback('/\{([a-z_]+)\}/', fn ($m) => array_key_exists($m[1], $vars) ? (string) $vars[$m[1]] : $m[0], $message);

        return trim((string) preg_replace('/[ \t]{2,}/', ' ', $text));
    }

    private function studentForContact(Account $account, int $contactId): ?EducationStudent
    {
        return EducationStudent::query()->forAccount($account->id)->where('contact_id', $contactId)->with(['contact', 'guardians.contact'])->first();
    }

    /** @param array{sent:int,failed:int,skipped:int} $into */
    private function add(array &$into, array $more): void
    {
        foreach ($more as $k => $v) {
            $into[$k] += $v;
        }
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', ',');
    }

    private function number(mixed $value): string
    {
        $f = (float) $value;

        return floor($f) == $f ? (string) (int) $f : rtrim(rtrim(number_format($f, 2, '.', ''), '0'), '.');
    }
}
