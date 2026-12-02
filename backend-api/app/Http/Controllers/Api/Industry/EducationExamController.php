<?php

namespace App\Http\Controllers\Api\Industry;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Jobs\SendEducationAlertsJob;
use App\Models\Education\EducationExam;
use App\Models\Education\EducationExamResult;
use App\Models\Education\EducationGroup;
use App\Models\Education\EducationStudent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\TabularExport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Education tests and results (2026-10-19, owner request): a test of one class / batch, each
 * student's marks (or absent) with a remark, and "Send results" — a WhatsApp to every parent.
 *
 *   GET|POST /industry/education/exams           PATCH|DELETE /exams/{id}
 *   GET|PUT  /industry/education/exams/{id}/results
 *   POST     /industry/education/exams/{id}/send
 */
class EducationExamController extends Controller
{
    use ResolvesTenantAccount;

    public function index(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $groupId = $request->integer('group_id') ?: null;
        $exams = EducationExam::query()->forAccount($account->id)
            ->when($groupId, fn ($q) => $q->where('group_id', $groupId))
            ->with('group:id,name')->withCount(['results', 'results as marked_count' => fn ($q) => $q->where(fn ($w) => $w->whereNotNull('marks')->orWhere('absent', true))])
            ->orderByDesc('exam_date')->orderByDesc('id')->limit(200)->get();

        return response()->json(['data' => $exams->map(fn (EducationExam $e) => $this->present($e))->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $data = $this->validated($request);
        $this->group($account->id, (int) $data['group_id']);
        $exam = EducationExam::create($data + ['account_id' => $account->id]);

        return response()->json(['message' => 'Test created.', 'data' => $this->present($exam->load('group:id,name'))], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $exam = $this->exam($account->id, $id);
        $data = $this->validated($request, partial: true);
        if (isset($data['group_id'])) {
            $this->group($account->id, (int) $data['group_id']);
        }
        $exam->update($data);

        return response()->json(['message' => 'Test updated.', 'data' => $this->present($exam->fresh('group:id,name'))]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $this->exam($account->id, $id)->delete();

        return response()->json(['message' => 'Test deleted.']);
    }

    /** The marks sheet: every student currently in the class / batch, with any marks saved. */
    public function results(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $exam = $this->exam($account->id, $id);

        return response()->json(['data' => $this->sheet($exam)]);
    }

    /**
     * 2026-12-02 — GET /exams/{id}/results/export (?format=xlsx): this test's marks sheet — the same students and
     * marks as the screen (the class's current members), sorted by name, with the percentage.
     */
    public function exportResults(Request $request, int $id): Response
    {
        $account = $this->requireTargetAccount($request);
        $request->validate(['format' => ['nullable', \Illuminate\Validation\Rule::in(['csv', 'xlsx'])]]);
        $exam = $this->exam($account->id, $id);
        $max = (float) $exam->max_marks;

        $rows = collect($this->sheet($exam)['students'])
            ->sortBy(fn ($r) => mb_strtolower((string) $r['name']).'|'.str_pad((string) $r['student_id'], 10, '0', STR_PAD_LEFT))
            ->map(fn ($r) => [
                $r['name'], $r['admission_number'],
                $r['absent'] ? '' : $r['marks'],
                $max,
                ! $r['absent'] && $r['marks'] !== null && $max > 0 ? round($r['marks'] / $max * 100, 1) : '',
                $r['absent'],
                $r['remarks'],
            ])->values();

        return TabularExport::download(
            $request,
            'results-'.$exam->name.'-'.$exam->exam_date?->toDateString(),
            ['Student', 'Admission no.', 'Marks', 'Max marks', 'Percentage', 'Absent', 'Remarks'],
            $rows,
            'Results',
        );
    }

    public function saveResults(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $exam = $this->exam($account->id, $id);
        $data = $request->validate([
            'records' => ['required', 'array', 'min:1', 'max:500'],
            'records.*.student_id' => ['required', 'integer'],
            'records.*.marks' => ['nullable', 'numeric', 'min:0'],
            'records.*.absent' => ['nullable', 'boolean'],
            'records.*.remarks' => ['nullable', 'string', 'max:255'],
        ]);

        $members = $exam->group->students()->pluck('education_students.id')->all();
        foreach ($data['records'] as $i => $r) {
            if (! in_array((int) $r['student_id'], $members, true)) {
                throw ValidationException::withMessages(["records.{$i}.student_id" => ['This student is not in the test\'s class / batch.']]);
            }
            if (($r['marks'] ?? null) !== null && (float) $r['marks'] > (float) $exam->max_marks) {
                throw ValidationException::withMessages(["records.{$i}.marks" => ['Marks cannot be more than '.(float) $exam->max_marks.'.']]);
            }
        }

        DB::transaction(function () use ($exam, $account, $data) {
            foreach ($data['records'] as $r) {
                EducationExamResult::updateOrCreate(
                    ['exam_id' => $exam->id, 'student_id' => (int) $r['student_id']],
                    ['account_id' => $account->id, 'marks' => ! empty($r['absent']) ? null : ($r['marks'] ?? null), 'absent' => (bool) ($r['absent'] ?? false), 'remarks' => $r['remarks'] ?? null],
                );
            }
        });

        return response()->json(['message' => 'Marks saved.', 'data' => $this->sheet($exam->fresh())]);
    }

    /** "Send results to parents" — queued; each parent gets each result once. */
    public function send(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $exam = $this->exam($account->id, $id);
        if (! $exam->results()->where(fn ($w) => $w->whereNotNull('marks')->orWhere('absent', true))->exists()) {
            throw ValidationException::withMessages(['results' => ['Enter and save the marks first.']]);
        }
        SendEducationAlertsJob::dispatch('exam', (int) $account->id, ['exam_id' => $exam->id]);

        return response()->json(['message' => 'Sending the results to parents on WhatsApp. See Education → Alerts for each message.'], 202);
    }

    // ------------------------------------------------------------------ internals

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'group_id' => [$req, 'integer'],
            'name' => [$req, 'string', 'max:120'],
            'subject' => ['nullable', 'string', 'max:80'],
            'exam_date' => [$req, 'date'],
            'max_marks' => [$req, 'numeric', 'min:1', 'max:100000'],
        ]);
    }

    /** @return array<string, mixed> */
    private function sheet(EducationExam $exam): array
    {
        $exam->loadMissing('group');
        $saved = EducationExamResult::query()->where('exam_id', $exam->id)->get()->keyBy('student_id');
        $students = $exam->group->students()->with('contact:id,name,phone_number')->orderBy('education_students.id')->get();

        return [
            'exam' => $this->present($exam),
            'students' => $students->map(fn (EducationStudent $s) => [
                'student_id' => $s->id,
                'name' => $s->contact?->name,
                'admission_number' => $s->admission_number,
                'marks' => isset($saved[$s->id]) && $saved[$s->id]->marks !== null ? (float) $saved[$s->id]->marks : null,
                'absent' => (bool) ($saved[$s->id]->absent ?? false),
                'remarks' => $saved[$s->id]->remarks ?? null,
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function present(EducationExam $e): array
    {
        return [
            'id' => $e->id,
            'group_id' => $e->group_id,
            'group_name' => $e->group?->name,
            'name' => $e->name,
            'subject' => $e->subject,
            'exam_date' => $e->exam_date?->toDateString(),
            'max_marks' => (float) $e->max_marks,
            'results_sent_at' => $e->results_sent_at?->toIso8601String(),
            'marked_count' => $e->marked_count ?? null,
        ];
    }

    private function exam(int $accountId, int $id): EducationExam
    {
        $exam = EducationExam::query()->forAccount($accountId)->with('group')->find($id);
        abort_if(! $exam, 404, 'Test not found.');

        return $exam;
    }

    private function group(int $accountId, int $id): EducationGroup
    {
        $group = EducationGroup::query()->forAccount($accountId)->find($id);
        abort_if(! $group, 422, 'Choose one of your classes / batches.');

        return $group;
    }
}
