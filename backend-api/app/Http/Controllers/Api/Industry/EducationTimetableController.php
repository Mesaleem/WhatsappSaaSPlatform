<?php

namespace App\Http\Controllers\Api\Industry;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Education\EducationAnnouncement;
use App\Models\Education\EducationGroup;
use App\Models\Education\EducationTimetableSlot;
use App\Services\Education\EducationTimetableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A class / batch's weekly timetable (2026-12-02).
 *
 *   GET  /industry/education/groups/{id}/timetable        the week's periods
 *   PUT  /industry/education/groups/{id}/timetable        { slots: [{day_of_week, start_time, end_time, subject, teacher?, room?}] } — replaces the week
 *   POST /industry/education/groups/{id}/timetable/send   { audience } — WhatsApp to the class (announcements module)
 */
class EducationTimetableController extends Controller
{
    use ResolvesTenantAccount;

    public function __construct(private readonly EducationTimetableService $timetable)
    {
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $group = $this->group($request, $id);

        return response()->json(['data' => $this->present($group)]);
    }

    public function save(Request $request, int $id): JsonResponse
    {
        $group = $this->group($request, $id);
        $time = ['required', 'string', 'regex:/^([01][0-9]|2[0-3]):[0-5][0-9]$/'];
        $data = $request->validate([
            'slots' => ['present', 'array', 'max:'.EducationTimetableService::MAX_SLOTS],
            'slots.*.day_of_week' => ['required', 'integer', 'between:1,7'],
            'slots.*.start_time' => $time,
            'slots.*.end_time' => $time,
            'slots.*.subject' => ['required', 'string', 'max:120'],
            'slots.*.teacher' => ['nullable', 'string', 'max:120'],
            'slots.*.room' => ['nullable', 'string', 'max:60'],
        ], ['slots.*.start_time.regex' => 'Use a time like 09:30.', 'slots.*.end_time.regex' => 'Use a time like 10:15.']);

        $this->timetable->replace($group, array_values($data['slots']));

        return response()->json(['message' => 'Timetable saved.', 'data' => $this->present($group)]);
    }

    public function send(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $group = $this->group($request, $id);
        $data = $request->validate(['audience' => ['required', Rule::in(EducationAnnouncement::AUDIENCES)]]);
        $announcement = $this->timetable->send($account, $group, $data['audience'], $request->user()?->id);

        return response()->json(['message' => 'Sending the timetable on WhatsApp now.', 'data' => $announcement], 202);
    }

    private function group(Request $request, int $id): EducationGroup
    {
        $account = $this->requireTargetAccount($request);
        $group = EducationGroup::query()->forAccount($account->id)->find($id);
        abort_if(! $group, 404, 'Class/batch not found.');

        return $group;
    }

    /** @return array<string, mixed> */
    private function present(EducationGroup $group): array
    {
        return [
            'group_id' => $group->id,
            'group_name' => $group->name,
            'slots' => $this->timetable->slots($group)->map(fn (EducationTimetableSlot $s) => [
                'id' => $s->id, 'day_of_week' => $s->day_of_week, 'start_time' => $s->start_time, 'end_time' => $s->end_time,
                'subject' => $s->subject, 'teacher' => $s->teacher, 'room' => $s->room,
            ])->values(),
        ];
    }
}
