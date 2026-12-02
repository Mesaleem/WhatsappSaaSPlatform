<?php

namespace App\Services\Education;

use App\Jobs\SendLeadWhatsAppAlertJob;
use App\Models\Account;
use App\Models\CrmLead;
use App\Models\Education\EducationGroup;
use App\Models\Education\EducationSetting;
use App\Models\Education\EducationStudent;
use App\Services\Crm\CrmLeadService;
use App\Support\PhoneNumberNormalizer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Admission enquiries (owner request 2026-12-02): enquiry → lead → student.
 *
 * An enquiry IS a CRM lead (crm_leads) whose contact is the enquiring parent, marked
 * attribution.channel = education_enquiry and carrying the student's name, the class / batch wanted
 * and the message. So the CRM's routing applies as for any lead (auto-assign, in-app + email notice,
 * the new-lead WhatsApp alert to the institute), and an Education-only account — whose plan has no CRM
 * screens — works it from Education → Enquiries.
 *
 * Admit = create the student (EducationStudentService) with the enquiring parent as guardian, put it in
 * the chosen class / batch, and mark the lead converted with attribution.student_id.
 */
class EducationEnquiryService
{
    public const CHANNEL = 'education_enquiry';

    public function __construct(
        private readonly CrmLeadService $leads,
        private readonly EducationStudentService $students,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data  parent_name, phone_number, email?, student_name, group_id?, message?
     */
    public function create(Account $account, array $data, string $source, bool $fromPublicForm = false): CrmLead
    {
        $group = $this->group($account, $data['group_id'] ?? null);

        $lead = $this->leads->create($account, [
            'phone_number' => (string) $data['phone_number'],
            'name' => $data['parent_name'],
            'email' => $data['email'] ?? null,
            'source' => $source,
            'requirement' => mb_substr(trim('Admission enquiry for '.$data['student_name'].($group ? " ({$group->name})" : '').'. '.($data['message'] ?? '')), 0, 2000),
            'attribution' => array_filter([
                'channel' => self::CHANNEL,
                'student_name' => $data['student_name'],
                'group_id' => $group?->id,
                'group_name' => $group?->name,
                'message' => isset($data['message']) ? mb_substr((string) $data['message'], 0, 1000) : null,
            ], fn ($v) => $v !== null && $v !== ''),
        ]);

        if ($fromPublicForm) {
            $this->thankParent($account, $lead, (string) $data['student_name']);
        }

        return $lead;
    }

    public function list(Account $account, ?string $status = null, int $perPage = 20): LengthAwarePaginator
    {
        return $this->query($account, $status)->paginate($perPage);
    }

    /**
     * The enquiries list query (newest first) — list() pages it, the export walks it with ->lazy().
     *
     * @return \Illuminate\Database\Eloquent\Builder<CrmLead>
     */
    public function query(Account $account, ?string $status = null)
    {
        return CrmLead::query()->where('account_id', $account->id)->where('attribution->channel', self::CHANNEL)
            ->when($status, fn ($q, $s) => $q->where('status', $s))
            ->with('contact:id,name,phone_number,email')
            ->orderByDesc('id');
    }

    public function find(Account $account, int $id): CrmLead
    {
        $lead = CrmLead::query()->where('account_id', $account->id)->where('attribution->channel', self::CHANNEL)->with('contact')->find($id);
        abort_if($lead === null, 404, 'Enquiry not found.');

        return $lead;
    }

    /** @return array<string, mixed> */
    public function present(CrmLead $lead): array
    {
        $a = (array) ($lead->attribution ?? []);

        return [
            'id' => $lead->id,
            'status' => $lead->status,
            'source' => $lead->source,
            'student_name' => $a['student_name'] ?? null,
            'parent_name' => $lead->contact?->name,
            'phone_number' => $lead->contact?->phone_number,
            'email' => $lead->contact?->email,
            'group_id' => $a['group_id'] ?? null,
            'group_name' => $a['group_name'] ?? null,
            'message' => $a['message'] ?? null,
            'student_id' => $a['student_id'] ?? null,
            'not_converted_reason' => $lead->not_converted_reason,
            'created_at' => $lead->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  student_phone, admission_number?, admission_date?, group_ids[]
     */
    public function admit(Account $account, CrmLead $lead, array $data): EducationStudent
    {
        if ($lead->status === CrmLead::STATUS_CONVERTED) {
            throw ValidationException::withMessages(['enquiry' => ['This enquiry is already admitted.']]);
        }
        $studentName = (string) (($lead->attribution['student_name'] ?? null) ?: 'Student');
        if (PhoneNumberNormalizer::normalize((string) $data['student_phone']) === PhoneNumberNormalizer::normalize((string) $lead->contact?->phone_number)) {
            throw ValidationException::withMessages(['student_phone' => ['Use the student’s own number or the other parent’s; this one is the enquiring parent’s.']]);
        }

        return DB::transaction(function () use ($account, $lead, $data, $studentName) {
            $student = $this->students->create($account, [
                'name' => $studentName,
                'phone_number' => (string) $data['student_phone'],
                'admission_number' => $data['admission_number'] ?? null,
                'admission_date' => $data['admission_date'] ?? now()->toDateString(),
                'group_ids' => $data['group_ids'] ?? [],
                'guardians' => [['contact_id' => $lead->contact_id, 'relationship' => 'parent']],
            ]);

            $this->leads->changeStatus($lead, CrmLead::STATUS_CONVERTED);
            $lead->forceFill(['attribution' => array_merge((array) $lead->attribution, ['student_id' => $student->id])])->save();

            return $student;
        });
    }

    private function group(Account $account, mixed $id): ?EducationGroup
    {
        if ($id === null || $id === '') {
            return null;
        }

        return EducationGroup::query()->forAccount($account->id)->where('status', 'active')->find((int) $id)
            ?? throw ValidationException::withMessages(['group_id' => ['Choose one of the listed classes.']]);
    }

    /** A form enquiry gets a thank-you on WhatsApp from the institute's QR number (when switched on). */
    private function thankParent(Account $account, CrmLead $lead, string $studentName): void
    {
        $settings = EducationSetting::for((int) $account->id);
        $account->loadMissing('currentSubscription');
        $phone = PhoneNumberNormalizer::normalize((string) $lead->contact?->phone_number);
        if (! ($settings->enquiry_auto_reply ?? true) || $phone === '' || $account->currentSubscription?->engine_type !== 'qr') {
            return;
        }

        $parent = trim((string) $lead->contact?->name) ?: 'Parent';
        $message = "Dear {$parent}, thank you for your admission enquiry for {$studentName} at {$account->company_name}. We will contact you shortly.";
        SendLeadWhatsAppAlertJob::dispatch((int) $account->id, (int) $lead->id, $phone, $message)->afterCommit();
    }
}
