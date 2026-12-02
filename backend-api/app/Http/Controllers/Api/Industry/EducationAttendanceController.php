<?php

namespace App\Http\Controllers\Api\Industry;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Education\EducationAttendance;
use App\Models\Education\EducationGroup;
use App\Models\Education\EducationStudent;
use App\Services\Education\EducationAttendanceService;
use App\Support\TabularExport;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 11 Task 3 — attendance under /api/industry/education.
 *
 *   GET /groups/{id}/attendance?date=YYYY-MM-DD   the sheet (current members + that day's marks + summary)
 *   PUT /groups/{id}/attendance                   save a whole sheet atomically/idempotently
 *   GET /students/{id}/attendance                 history (group / date filters) + totals
 *
 * Authorization is `industry.guard:education,attendance` on the route (view-education for GET,
 * manage-education + an active subscription for PUT). This controller resolves the TARGET account
 * (Super Admin must pass ?account_id=), looks the group/student up INSIDE it (a foreign id is a 404), and
 * hands everything to EducationAttendanceService — the same entry point automation will use.
 */
class EducationAttendanceController extends Controller
{
    use ResolvesTenantAccount;

    private const PER_PAGE_MAX = 100;

    public function __construct(private readonly EducationAttendanceService $attendance)
    {
    }

    public function sheet(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $data = $request->validate(['date' => ['required', 'string']]);
        $group = $this->group($account->id, $id);

        return response()->json(['data' => $this->attendance->sheet($account, $group, $data['date'])]);
    }

    public function save(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $data = $request->validate([
            'date' => ['required', 'string'],
            'records' => ['required', 'array', 'min:1', 'max:500'],
            'records.*.student_id' => ['required', 'integer'],
            'records.*.status' => ['required', 'string', Rule::in(EducationAttendance::STATUSES)],
        ]);
        $group = $this->group($account->id, $id);

        $result = $this->attendance->saveSheet($account, $group, $data['date'], $data['records'], $request->user()?->id);

        // 2026-10-19 — parents of absent (and, if switched on, late) students get a WhatsApp alert, once per day.
        $flagged = array_values(array_filter($data['records'], fn ($r) => in_array($r['status'], ['absent', 'late'], true)));
        if ($flagged !== []) {
            \App\Jobs\SendEducationAlertsJob::dispatch('attendance', (int) $account->id, ['group_id' => $group->id, 'date' => $data['date'], 'records' => $flagged]);
        }

        return response()->json([
            'message' => 'Attendance saved.',
            'created' => $result['created'], 'updated' => $result['updated'], 'unchanged' => $result['unchanged'],
            'data' => $result['sheet'],
        ]);
    }

    public function studentHistory(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $filters = $request->validate([
            'group_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'string'],
            'to' => ['nullable', 'string'],
            'status' => ['nullable', Rule::in(EducationAttendance::STATUSES)],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);
        $student = EducationStudent::query()->forAccount($account->id)->with('contact')->find($id);
        abort_if(! $student, 404, 'Student not found.');
        if (! empty($filters['group_id'])) {
            $this->group($account->id, (int) $filters['group_id']); // a foreign group filter is a 404, not an empty list
        }

        $result = $this->attendance->history($account, $student, $filters, min((int) $request->integer('per_page', 31), self::PER_PAGE_MAX));
        $page = $result['page'];

        return response()->json([
            'student' => ['id' => $student->id, 'name' => $student->contact?->name, 'phone_number' => $student->contact?->phone_number, 'admission_number' => $student->admission_number],
            'summary' => $result['summary'],
            'data' => $page->getCollection()->map(fn (EducationAttendance $a) => [
                'id' => $a->id,
                'attendance_date' => $a->attendance_date->toDateString(),
                'status' => $a->status,
                'group' => $a->group ? ['id' => $a->group->id, 'name' => $a->group->name, 'kind' => $a->group->kind, 'academic_year' => $a->group->academic_year, 'status' => $a->group->status] : null,
            ])->values(),
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]);
    }

    /** The longest register one export covers. */
    private const EXPORT_MAX_DAYS = 366;

    /**
     * 2026-12-02 — GET /groups/{id}/attendance/export?from=&to= (?format=xlsx): the class's attendance REGISTER
     * — one row per student, one column per date on which attendance was taken (P / A / L, blank = not marked),
     * then that student's Present / Absent / Late totals and attendance %. This is the layout of the paper
     * register a school already keeps and hands to a parent or inspector; a long "one row per student per date"
     * list would be 30× longer for a month and needs a pivot table before anyone can read it.
     *
     * Rows: the class's current members plus anyone with a mark in the range (a student who left mid-term keeps
     * their history). Attendance % = (present + late) / marked days, as on the student's history screen.
     */
    public function export(Request $request, int $id): Response
    {
        $account = $this->requireTargetAccount($request);
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'format' => ['nullable', Rule::in(['csv', 'xlsx'])],
        ]);
        if (Carbon::parse($data['from'])->diffInDays(Carbon::parse($data['to'])) + 1 > self::EXPORT_MAX_DAYS) {
            throw ValidationException::withMessages(['to' => ['Export at most '.self::EXPORT_MAX_DAYS.' days at a time.']]);
        }
        $group = $this->group($account->id, $id);

        // [student_id][Y-m-d] => status — at most (students × marked days) small rows for one class.
        $marks = [];
        $dates = [];
        $records = EducationAttendance::query()->forAccount($account->id)->where('group_id', $group->id)
            ->whereDate('attendance_date', '>=', $data['from'])->whereDate('attendance_date', '<=', $data['to'])
            ->toBase()->select(['student_id', 'attendance_date', 'status'])->cursor();
        foreach ($records as $r) {
            $date = substr((string) $r->attendance_date, 0, 10);
            $marks[(int) $r->student_id][$date] = $r->status;
            $dates[$date] = true;
        }
        ksort($dates);
        $dates = array_keys($dates);

        $members = $group->students()->pluck('education_students.id')->all();
        $students = EducationStudent::query()->forAccount($account->id)
            ->whereIn('education_students.id', array_values(array_unique([...$members, ...array_keys($marks)])))
            ->join('contacts', function ($join) {
                $join->on('contacts.id', '=', 'education_students.contact_id')->on('contacts.account_id', '=', 'education_students.account_id');
            })
            ->select('education_students.*', 'contacts.name as contact_name')
            ->orderBy('contacts.name')->orderBy('education_students.id')
            ->get();

        $code = ['present' => 'P', 'absent' => 'A', 'late' => 'L'];
        $rows = $students->map(function (EducationStudent $s) use ($marks, $dates, $code) {
            $own = $marks[$s->id] ?? [];
            $count = array_count_values($own) + ['present' => 0, 'absent' => 0, 'late' => 0];
            $marked = count($own);
            $attended = 0;
            foreach (EducationAttendance::ATTENDED as $status) {
                $attended += $count[$status] ?? 0;
            }

            return [
                $s->contact_name, $s->admission_number,
                ...array_map(fn ($d) => isset($own[$d]) ? ($code[$own[$d]] ?? $own[$d]) : '', $dates),
                $count['present'], $count['absent'], $count['late'],
                $marked === 0 ? '' : round($attended / $marked * 100, 1),
            ];
        });

        return TabularExport::download(
            $request,
            'attendance-'.$group->name.'-'.$data['from'].'-to-'.$data['to'],
            ['Student', 'Admission no.', ...$dates, 'Present', 'Absent', 'Late', 'Attendance %'],
            $rows,
            'Attendance',
        );
    }

    private function group(int $accountId, int $id): EducationGroup
    {
        $group = EducationGroup::query()->forAccount($accountId)->find($id);
        abort_if(! $group, 404, 'Class/batch not found.');

        return $group;
    }
}
