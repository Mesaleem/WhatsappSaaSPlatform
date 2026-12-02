<?php

namespace App\Http\Controllers\Api\Industry;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\CrmLead;
use App\Services\Crm\CrmLeadService;
use App\Services\Education\EducationEnquiryService;
use App\Support\TabularExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Education → Enquiries (2026-12-02): admission enquiries (CRM leads marked education_enquiry) and
 * "Admit" (enquiry → student).
 *
 *   GET  /industry/education/enquiries            ?status=
 *   POST /industry/education/enquiries            a walk-in / phone enquiry typed in by staff
 *   POST /industry/education/enquiries/{id}/admit
 *   POST /industry/education/enquiries/{id}/status  { status: new|contacted|not_converted, reason? }
 */
class EducationEnquiryController extends Controller
{
    use ResolvesTenantAccount;

    public function __construct(private readonly EducationEnquiryService $enquiries)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(CrmLead::STATUSES)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = $this->enquiries->list($account, $filters['status'] ?? null, (int) ($filters['per_page'] ?? 20));
        $page->setCollection($page->getCollection()->map(fn (CrmLead $l) => $this->enquiries->present($l)));

        return response()->json($page);
    }

    /** 2026-12-02 — GET /enquiries/export (?status=, ?format=xlsx): every enquiry the list shows, newest first. */
    public function export(Request $request): Response
    {
        $account = $this->requireTargetAccount($request);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(CrmLead::STATUSES)],
            'format' => ['nullable', Rule::in(['csv', 'xlsx'])],
        ]);
        $labels = [CrmLead::STATUS_NEW => 'New', CrmLead::STATUS_CONTACTED => 'Contacted', CrmLead::STATUS_CONVERTED => 'Admitted', CrmLead::STATUS_NOT_CONVERTED => 'Closed'];

        $rows = $this->enquiries->query($account, $filters['status'] ?? null)->lazyInOrder(500)->map(function (CrmLead $lead) use ($labels) {
            $e = $this->enquiries->present($lead);

            return [
                $lead->created_at?->format('Y-m-d H:i'),
                $e['student_name'], $e['parent_name'], $e['phone_number'], $e['email'],
                $e['group_name'], $e['message'],
                $labels[$e['status']] ?? $e['status'], $e['not_converted_reason'], $e['source'],
            ];
        });

        return TabularExport::download($request, 'admission-enquiries', [
            'Received', 'Student name', 'Parent name', 'Parent phone', 'Email', 'Class / batch wanted', 'Message', 'Status', 'Reason closed', 'Source',
        ], $rows, 'Enquiries');
    }

    public function store(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $lead = $this->enquiries->create($account, $this->validated($request), CrmLead::SOURCE_MANUAL);

        return response()->json(['message' => 'Enquiry added.', 'data' => $this->enquiries->present($lead->fresh('contact'))], 201);
    }

    public function admit(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $lead = $this->enquiries->find($account, $id);
        $data = $request->validate([
            'student_phone' => ['required', 'string', 'max:30'],
            'admission_number' => ['nullable', 'string', 'max:50'],
            'admission_date' => ['nullable', 'date'],
            'group_ids' => ['nullable', 'array', 'max:20'],
            'group_ids.*' => ['integer'],
        ]);
        $student = $this->enquiries->admit($account, $lead, $data);

        return response()->json(['message' => 'Student admitted.', 'data' => ['student_id' => $student->id, 'enquiry' => $this->enquiries->present($lead->fresh('contact'))]], 201);
    }

    public function status(Request $request, int $id, CrmLeadService $leads): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $lead = $this->enquiries->find($account, $id);
        $data = $request->validate([
            // Converted only through Admit, so a converted enquiry always has its student.
            'status' => ['required', Rule::in([CrmLead::STATUS_NEW, CrmLead::STATUS_CONTACTED, CrmLead::STATUS_NOT_CONVERTED])],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        abort_if($lead->status === CrmLead::STATUS_CONVERTED, 422, 'This enquiry is already admitted.');
        $lead = $leads->changeStatus($lead, $data['status'], $data['reason'] ?? null);

        return response()->json(['message' => 'Enquiry updated.', 'data' => $this->enquiries->present($lead->fresh('contact'))]);
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'student_name' => ['required', 'string', 'max:120'],
            'parent_name' => ['required', 'string', 'max:120'],
            'phone_number' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9 ()-]{8,20}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'group_id' => ['nullable', 'integer'],
            'message' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate(self::rules(), ['phone_number.regex' => 'Enter a valid mobile number.']);
    }
}
