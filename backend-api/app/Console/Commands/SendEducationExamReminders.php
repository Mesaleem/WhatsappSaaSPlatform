<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\AccountIndustry;
use App\Models\Education\EducationAlertSetting;
use App\Services\Education\EducationAlertService;
use Illuminate\Console\Command;
use Throwable;

/** Daily (2026-12-02): "test coming up" WhatsApp to parents, for accounts that switched it on. */
class SendEducationExamReminders extends Command
{
    protected $signature = 'education:exam-reminders';

    protected $description = 'WhatsApp reminders to parents before a test (Education → Parent alerts → Test reminder).';

    public function handle(EducationAlertService $alerts): int
    {
        $accountIds = EducationAlertSetting::query()
            ->whereIn('account_id', AccountIndustry::query()->where('industry', 'education')->select('account_id'))
            ->pluck('account_id');

        foreach (Account::query()->whereIn('id', $accountIds)->where('status', 'active')->get() as $account) {
            try {
                $r = $alerts->sendExamReminders($account);
                if ($r['sent'] + $r['failed'] > 0) {
                    $this->info("Account #{$account->id}: {$r['sent']} sent, {$r['failed']} failed, {$r['skipped']} already sent.");
                }
            } catch (Throwable $e) {
                $this->error("Account #{$account->id}: ".$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
