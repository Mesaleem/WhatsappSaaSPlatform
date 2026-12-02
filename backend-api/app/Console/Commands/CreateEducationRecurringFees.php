<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\AccountIndustry;
use App\Services\Education\EducationRecurringFeeService;
use Illuminate\Console\Command;
use Throwable;

/** Daily (2026-12-02): the next monthly / quarterly / yearly fee for each student, a week before it is due. */
class CreateEducationRecurringFees extends Command
{
    protected $signature = 'education:recurring-fees';

    protected $description = 'Create the next repeating fee (monthly, quarterly, half-yearly, yearly) for every active student.';

    public function handle(EducationRecurringFeeService $recurring): int
    {
        $accounts = Account::query()->where('status', 'active')
            ->whereIn('id', AccountIndustry::query()->where('industry', 'education')->select('account_id'))->get();

        foreach ($accounts as $account) {
            try {
                $created = $recurring->run($account);
                if ($created > 0) {
                    $this->info("Account #{$account->id}: {$created} fee(s) created.");
                }
            } catch (Throwable $e) {
                $this->error("Account #{$account->id}: ".$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
