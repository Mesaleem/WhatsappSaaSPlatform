<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\Collections\CollectionPayment;
use App\Models\Education\EducationExam;
use App\Models\Education\EducationGroup;
use App\Services\Education\EducationAlertService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Education alerts to parents (2026-10-19), sent off the request on the default queue: a sheet of 40
 * absent students never holds up "Attendance saved". Safe to run twice — EducationAlertService claims
 * each parent + event once (education_alerts unique key).
 */
class SendEducationAlertsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    /** @param array<string, mixed> $args */
    public function __construct(public readonly string $kind, public readonly int $accountId, public readonly array $args)
    {
        $this->afterCommit();
    }

    public function handle(EducationAlertService $alerts): void
    {
        $account = Account::find($this->accountId);
        if (! $account) {
            return;
        }

        match ($this->kind) {
            'attendance' => ($group = EducationGroup::query()->forAccount($account->id)->find((int) $this->args['group_id']))
                ? $alerts->attendanceSaved($account, $group, (string) $this->args['date'], (array) $this->args['records'])
                : null,
            'payment' => ($payment = CollectionPayment::query()->forAccount($account->id)->find((int) $this->args['payment_id']))
                ? $alerts->paymentRecorded($account, $payment)
                : null,
            'exam' => ($exam = EducationExam::query()->forAccount($account->id)->find((int) $this->args['exam_id']))
                ? $alerts->sendExamResults($account, $exam)
                : null,
            'announcement' => ($a = \App\Models\Education\EducationAnnouncement::query()->forAccount($account->id)->find((int) $this->args['announcement_id']))
                ? app(\App\Services\Education\EducationAnnouncementService::class)->send($account, $a)
                : null,
            'report' => $alerts->reportsFor($account, $alerts->settings($account)['attendance_report'], 'manual', \Illuminate\Support\Carbon::parse($this->args['from']), \Illuminate\Support\Carbon::parse($this->args['to']), (string) $this->args['label']),
            default => null,
        };
    }
}
