<?php

namespace App\Services\Education;

use App\Jobs\SendEducationAlertsJob;
use App\Models\Account;
use App\Models\Education\EducationAnnouncement;
use App\Models\Education\EducationGroup;
use App\Models\Education\EducationTimetableSlot;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A class / batch's weekly timetable (2026-12-02): saved as a whole week at once, and sent to the
 * class's parents / students as a WhatsApp message through the announcement pipeline (kind timetable,
 * so it shows in the Announcements history with its sent / failed counts).
 */
class EducationTimetableService
{
    public const MAX_SLOTS = 80;

    /** @return Collection<int, EducationTimetableSlot> */
    public function slots(EducationGroup $group): Collection
    {
        return EducationTimetableSlot::query()->forAccount((int) $group->account_id)->where('group_id', $group->id)
            ->orderBy('day_of_week')->orderBy('start_time')->orderBy('id')->get();
    }

    /**
     * Replace the week. Each row: day_of_week 1–7, start_time / end_time "HH:MM" (end after start),
     * subject, teacher?, room?. Two periods on the same day may not overlap.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return Collection<int, EducationTimetableSlot>
     */
    public function replace(EducationGroup $group, array $rows): Collection
    {
        $byDay = [];
        foreach ($rows as $i => $row) {
            if ($row['end_time'] <= $row['start_time']) {
                throw ValidationException::withMessages(["slots.{$i}.end_time" => 'The end time must be after the start time.']);
            }
            foreach ($byDay[$row['day_of_week']] ?? [] as $other) {
                if ($row['start_time'] < $other['end_time'] && $other['start_time'] < $row['end_time']) {
                    $day = EducationTimetableSlot::DAYS[$row['day_of_week']];
                    throw ValidationException::withMessages(["slots.{$i}.start_time" => "{$day} {$row['start_time']}–{$row['end_time']} overlaps {$other['start_time']}–{$other['end_time']}."]);
                }
            }
            $byDay[$row['day_of_week']][] = $row;
        }

        DB::transaction(function () use ($group, $rows) {
            EducationTimetableSlot::query()->forAccount((int) $group->account_id)->where('group_id', $group->id)->delete();
            foreach ($rows as $row) {
                EducationTimetableSlot::create([
                    'account_id' => $group->account_id,
                    'group_id' => $group->id,
                    'day_of_week' => (int) $row['day_of_week'],
                    'start_time' => $row['start_time'],
                    'end_time' => $row['end_time'],
                    'subject' => trim((string) $row['subject']),
                    'teacher' => $this->blankToNull($row['teacher'] ?? null),
                    'room' => $this->blankToNull($row['room'] ?? null),
                ]);
            }
        });

        return $this->slots($group);
    }

    /** The WhatsApp text: one block per day, one line per period. {name} / {institute} filled per person. */
    public function text(EducationGroup $group): string
    {
        $lines = ["Dear {name}, here is the timetable for {$group->name}:"];
        foreach ($this->slots($group)->groupBy('day_of_week') as $day => $slots) {
            $lines[] = '';
            $lines[] = EducationTimetableSlot::DAYS[(int) $day];
            foreach ($slots as $s) {
                $extra = array_filter([$s->teacher, $s->room ? 'Room '.$s->room : null]);
                $lines[] = "{$s->start_time}–{$s->end_time} {$s->subject}".($extra ? ' ('.implode(', ', $extra).')' : '');
            }
        }
        $lines[] = '';
        $lines[] = '— {institute}';

        return implode("\n", $lines);
    }

    public function send(Account $account, EducationGroup $group, string $audience, ?int $userId): EducationAnnouncement
    {
        if (! $this->slots($group)->count()) {
            abort(422, 'Add the timetable first.');
        }

        $announcement = EducationAnnouncement::create([
            'account_id' => $account->id,
            'kind' => 'timetable',
            'audience' => $audience,
            'group_ids' => [$group->id],
            'message' => mb_substr($this->text($group), 0, 4000),
            'status' => 'queued',
            'created_by_user_id' => $userId,
        ]);
        SendEducationAlertsJob::dispatch('announcement', (int) $account->id, ['announcement_id' => $announcement->id]);

        return $announcement;
    }

    private function blankToNull(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : $value;

        return $value === null || $value === '' ? null : (string) $value;
    }
}
