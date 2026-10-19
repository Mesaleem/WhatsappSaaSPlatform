<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\AccountIndustry;
use App\Models\Education\EducationAlertSetting;
use App\Services\Education\EducationAlertService;
use Illuminate\Console\Command;
use Throwable;

/** Daily (2026-10-19): weekly (Monday) / monthly (1st) / quarterly attendance + test reports to parents. */
class SendEducationAttendanceReports extends Command
{
    protected $signature = 'education:attendance-reports';

    protected $description = 'WhatsApp attendance and test reports to parents, for each period that just ended.';

    public function handle(EducationAlertService $alerts): int
    {
        $accountIds = EducationAlertSetting::query()
            ->whereIn('account_id', AccountIndustry::query()->where('industry', 'education')->select('account_id'))
            ->pluck('account_id');

        foreach (Account::query()->whereIn('id', $accountIds)->where('status', 'active')->get() as $account) {
            try {
                $r = $alerts->sendAttendanceReports($account);
                if ($r['sent'] + $r['failed'] > 0) {
                    $this->info("Account #{$account->id}: {$r['sent']} sent, {$r['failed']} failed.");
                }
            } catch (Throwable $e) {
                $this->error("Account #{$account->id}: ".$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
