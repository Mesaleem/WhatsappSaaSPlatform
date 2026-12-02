<?php

namespace App\Services\Education;

use App\Models\Account;
use App\Models\ContactGroup;
use App\Models\Education\EducationAnnouncement;
use App\Models\Education\EducationStudent;
use App\Models\MessageTemplate;
use App\Services\Groups\GroupMessageDispatcher;
use App\Support\PhoneNumberNormalizer;
use Throwable;

/**
 * Education announcements (2026-10-19): one notice — a holiday, a timing change, notes (with a PDF /
 * image) or any message — to the parents and / or students of the chosen classes / batches (all when
 * none is chosen). A parent of two students gets it once. Optionally also posted into one of the
 * school's WhatsApp groups (Contact Groups), through the existing group send, as the school's own
 * auto-approved "Announcement" template ({{message}}).
 */
class EducationAnnouncementService
{
    public function __construct(private readonly EducationAlertService $alerts)
    {
    }

    public function send(Account $account, EducationAnnouncement $a): EducationAnnouncement
    {
        $students = EducationStudent::query()->forAccount($account->id)->where('status', 'active')
            ->when(! empty($a->group_ids), fn ($q) => $q->whereHas('groups', fn ($g) => $g->whereIn('education_groups.id', $a->group_ids)))
            ->with(['contact', 'guardians.contact'])->get();

        $media = $a->media_url ? ['type' => $a->media_type ?: 'document', 'url' => $a->media_url, 'filename' => $a->media_name] : null;
        $sent = 0;
        $failed = 0;
        $seen = [];

        foreach ($students as $student) {
            $people = [];
            if (in_array($a->audience, ['parents', 'both'], true)) {
                foreach ($student->guardians as $link) {
                    $people[] = $link->contact;
                }
            }
            if (in_array($a->audience, ['students', 'both'], true)) {
                $people[] = $student->contact;
            }

            foreach (array_filter($people) as $contact) {
                $phone = PhoneNumberNormalizer::normalize((string) $contact->phone_number);
                if ($phone === '' || isset($seen[$phone])) {
                    continue;
                }
                $seen[$phone] = true;
                $text = $this->heading($a).EducationAlertService::render($a->message, ['name' => (string) $contact->name, 'institute' => (string) $account->company_name]);
                $outcome = $this->alerts->deliver($account, 'announcement', "announcement:{$a->id}", $student->id, (int) $contact->id, $phone, $text, null, [], $media);
                $sent += $outcome === 'sent' ? 1 : 0;
                $failed += $outcome === 'failed' ? 1 : 0;
            }
        }

        $groupStatus = null;
        if ($a->contact_group_id) {
            $groupStatus = $this->postToGroup($account, $a);
        }

        $a->forceFill([
            'status' => 'sent', 'sent_count' => $sent, 'failed_count' => $failed,
            'group_post_status' => $groupStatus, 'sent_at' => now(),
        ])->save();

        return $a;
    }

    /** Homework (2026-12-02) starts with its subject and due date, so parents see what and by when. */
    private function heading(EducationAnnouncement $a): string
    {
        if ($a->kind !== 'homework') {
            return '';
        }
        $lines = ['📚 Homework'.($a->subject ? ' — '.$a->subject : '')];
        if ($a->due_date) {
            $lines[] = 'Due: '.$a->due_date->format('D, j M');
        }

        return implode("\n", $lines)."\n\n";
    }

    /** Post into a WhatsApp group (native group on QR = one message in the group chat). */
    private function postToGroup(Account $account, EducationAnnouncement $a): string
    {
        $group = ContactGroup::query()->where('account_id', $account->id)->find($a->contact_group_id);
        if (! $group) {
            return 'group_not_found';
        }

        try {
            $result = GroupMessageDispatcher::dispatch($account->id, $group->id, $this->announcementTemplate($account)->id, [
                'message' => $this->heading($a).EducationAlertService::render($a->message, ['name' => '', 'institute' => (string) $account->company_name]),
            ], 'education', null, false, null, $a->media_url);
        } catch (Throwable $e) {
            report($e);

            return 'failed';
        }

        return (string) ($result['status'] ?? 'failed');
    }

    /** The school's own "Announcement" template — just {{message}} — approved for its group sends. */
    public function announcementTemplate(Account $account): MessageTemplate
    {
        $code = 'EDU_ANNOUNCEMENT_'.$account->id;
        $template = MessageTemplate::query()->where('template_code', $code)->first();
        if ($template) {
            return $template;
        }

        $template = new MessageTemplate([
            'account_id' => $account->id,
            'template_code' => $code,
            'title' => 'School announcement',
            'template_body' => '{{message}}',
        ]);
        $template->forceFill(['status' => 'approved'])->save();

        return $template;
    }
}
