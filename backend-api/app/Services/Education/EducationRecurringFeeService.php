<?php

namespace App\Services\Education;

use App\Models\Account;
use App\Models\Collections\CollectionChargeAssignment;
use App\Models\Collections\CollectionChargeItem;
use App\Models\Education\EducationStudent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Repeating fees (2026-12-02). A fee item whose frequency is monthly / quarterly / half_yearly / yearly
 * is assigned by hand ONCE to a student (first due date and amount). After that, every day
 * (education:recurring-fees) the next one is created DAYS_AHEAD days before it falls due — same fee,
 * same amount as the student's latest one, due date moved on by one period — so the fee reminders and
 * the parents' fee page pick it up on their own.
 *
 * Stops for a student who is no longer active, for an archived fee item, and when the student's latest
 * one was cancelled (cancelling the latest fee is how a school stops it for one student). Never creates
 * the same fee + due date twice (the core's duplicate check) and catches up at most MAX_CATCH_UP periods.
 */
class EducationRecurringFeeService
{
    public const DAYS_AHEAD = 7;

    private const MAX_CATCH_UP = 3;

    public const MONTHS = ['monthly' => 1, 'quarterly' => 3, 'half_yearly' => 6, 'yearly' => 12];

    public function __construct(private readonly EducationFeeService $fees)
    {
    }

    /** @return int how many fees were created */
    public function run(Account $account, ?Carbon $today = null): int
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $items = CollectionChargeItem::query()->forAccount($account->id)->where('scope', EducationFeeService::SCOPE)
            ->where('status', 'active')->whereIn('frequency', array_keys(self::MONTHS))->get();
        $created = 0;

        foreach ($items as $item) {
            // The latest fee per student (ordered ascending, so the last one per contact wins).
            $latestPerStudent = CollectionChargeAssignment::query()->forAccount($account->id)->where('charge_item_id', $item->id)
                ->whereNotNull('due_date')->orderBy('due_date')->orderBy('id')->get()->keyBy('contact_id');

            foreach ($latestPerStudent as $contactId => $latest) {
                if ($latest->cancelled_at !== null) {
                    continue;
                }
                $active = EducationStudent::query()->forAccount($account->id)->where('contact_id', $contactId)->where('status', 'active')->exists();
                if (! $active) {
                    continue;
                }

                $due = $latest->due_date->copy();
                for ($i = 0; $i < self::MAX_CATCH_UP; $i++) {
                    $due = $due->copy()->addMonthsNoOverflow(self::MONTHS[$item->frequency]);
                    if ($due->copy()->subDays(self::DAYS_AHEAD)->gt($today)) {
                        break;
                    }
                    try {
                        $this->fees->core()->assign($account, EducationFeeService::SCOPE, (int) $contactId, [
                            'charge_item_id' => $item->id, 'amount_due' => (string) $latest->amount_due, 'due_date' => $due->toDateString(),
                        ]);
                        $created++;
                    } catch (ValidationException) {
                        // Already there (assigned by hand, or an earlier run): nothing to do for this period.
                    } catch (Throwable $e) {
                        Log::warning('Recurring fee not created.', ['account_id' => $account->id, 'item' => $item->id, 'contact' => $contactId, 'error' => $e->getMessage()]);
                        break;
                    }
                }
            }
        }

        return $created;
    }
}
