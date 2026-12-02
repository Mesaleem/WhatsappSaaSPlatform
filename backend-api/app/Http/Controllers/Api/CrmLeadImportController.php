<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\CrmLead;
use App\Services\Batches\RecipientFileParser;
use App\Services\Crm\CrmLeadService;
use App\Support\CrmVisibility;
use App\Support\PhoneNumberNormalizer;
use App\Support\TabularExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * QA fixes (2026-10-14) — POST /api/crm/leads/import: leads from a CSV / Excel file.
 * 2026-12-02 (owner request) — GET /api/crm/leads/import-template (the sample file) and the
 * shared import result shape {message, created, skipped, failed, errors:[{line, message}]}.
 *
 * The file's first row names the columns (name, phone, email, company, requirement — phone is
 * required; common variants such as "mobile" or "full name" are understood). A number that already
 * has a CRM lead is SKIPPED (reported in `skipped`, never duplicated), so importing the same file
 * twice adds nothing. Each row is its own save: a bad row is reported with its spreadsheet line
 * number and the others still import. At most MAX_ROWS rows per file.
 */
class CrmLeadImportController extends Controller
{
    use ResolvesTenantAccount;

    public const MAX_ROWS = 1000;

    private const COLUMNS = [
        'phone' => ['phone', 'phone_number', 'mobile', 'mobile_number', 'number', 'whatsapp', 'contact', 'contact_number'],
        'name' => ['name', 'full_name', 'customer', 'customer_name', 'lead_name', 'contact_name'],
        'email' => ['email', 'email_address', 'e_mail'],
        'company_name' => ['company', 'company_name', 'business', 'organisation', 'organization'],
        'requirement' => ['requirement', 'notes', 'note', 'interest', 'message', 'details'],
    ];

    private const TEMPLATE_HEADERS = ['name', 'phone', 'email', 'company', 'requirement'];

    private const SAMPLE = [
        ['Ravi Kumar', '919876500001', 'ravi@example.com', 'Kumar Traders', '2BHK flat near the metro'],
        ['Meena Iyer', '919876500002', '', '', 'Call back after 6 pm'],
    ];

    /** GET /api/crm/leads/import-template — Excel by default, ?format=csv for CSV. */
    public function template(Request $request): Response
    {
        $this->requireAccount($request);

        return TabularExport::template($request, 'crm-leads-import-sample', self::TEMPLATE_HEADERS, self::SAMPLE, 'Leads');
    }

    public function __invoke(Request $request, RecipientFileParser $parser, CrmLeadService $leads): JsonResponse
    {
        $account = $this->requireAccount($request);
        $request->validate(
            ['file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:2048']],
            ['file.mimes' => 'Upload the Excel (.xlsx) or .csv file — download the sample to see the columns.'],
        );

        $file = $request->file('file');
        $ext = strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension() ?: 'csv'));
        $rows = $parser->rows($file->getRealPath(), $ext === 'xlsx' ? 'xlsx' : 'csv');
        if (count($rows) < 2) {
            return response()->json(['message' => 'The file has no leads. The first row must name the columns (name, phone, email, ...).', 'error_code' => 'EMPTY_FILE'], 422);
        }
        if (count($rows) > self::MAX_ROWS + 1) {
            return response()->json(['message' => 'At most '.number_format(self::MAX_ROWS).' leads per file.', 'error_code' => 'TOO_MANY_ROWS'], 422);
        }

        $header = array_map(fn ($h) => trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $h)), '_'), $rows[0]);
        $index = [];
        foreach (self::COLUMNS as $field => $names) {
            foreach ($header as $i => $h) {
                if (in_array($h, $names, true)) {
                    $index[$field] = $i;
                    break;
                }
            }
        }
        if (! isset($index['phone'])) {
            return response()->json(['message' => 'No phone column found. Name one column "phone" (or "mobile") — download the sample file to see the columns.', 'error_code' => 'NO_PHONE_COLUMN'], 422);
        }

        $assignee = CrmVisibility::seesAll($request->user()) ? null : $request->user()->id;
        $created = 0;
        $skipped = 0;
        $errors = [];
        foreach (array_slice($rows, 1) as $i => $row) {
            $line = $i + 2; // spreadsheet line number (the header is line 1)
            if (implode('', array_map(fn ($c) => trim((string) $c), $row)) === '') {
                continue;
            }
            $value = fn (string $field) => isset($index[$field]) ? trim((string) ($row[$index[$field]] ?? '')) : '';
            try {
                $phone = PhoneNumberNormalizer::normalize($value('phone'));
                if (! preg_match('/^[0-9]{10,15}$/', $phone)) {
                    throw ValidationException::withMessages(['phone' => ['A valid phone number (10–15 digits, with the country code) is required.']]);
                }
                $email = $value('email');
                if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw ValidationException::withMessages(['email' => ["\"{$email}\" is not a valid email address."]]);
                }
                $contactId = Contact::query()->where('account_id', $account->id)->where('phone_number', $phone)->value('id');
                if ($contactId !== null && CrmLead::query()->where('account_id', $account->id)->where('contact_id', $contactId)->exists()) {
                    $skipped++;

                    continue;
                }
                $leads->create($account, array_filter([
                    'phone_number' => $phone,
                    'name' => $value('name') !== '' ? mb_substr($value('name'), 0, 255) : null,
                    'email' => $email !== '' ? $email : null,
                    'company_name' => $value('company_name') !== '' ? mb_substr($value('company_name'), 0, 191) : null,
                    'requirement' => $value('requirement') !== '' ? mb_substr($value('requirement'), 0, 2000) : null,
                    'source' => CrmLead::SOURCE_MANUAL,
                    'assigned_user_id' => $assignee,
                ], fn ($v) => $v !== null));
                $created++;
            } catch (ValidationException $e) {
                $errors[] = ['line' => $line, 'message' => (string) collect($e->errors())->flatten()->first()];
            } catch (Throwable $e) {
                report($e);
                $errors[] = ['line' => $line, 'message' => 'This row could not be saved.'];
            }
        }

        $failed = count($errors);

        return response()->json([
            'message' => "{$created} lead(s) imported"
                .($skipped ? ", {$skipped} skipped (already in the CRM)" : '')
                .($failed ? ", {$failed} row(s) need attention" : '').'.',
            'created' => $created,
            'skipped' => $skipped,
            'failed' => $failed,
            'errors' => array_slice($errors, 0, 200),
        ], $failed > 0 && $created === 0 && $skipped === 0 ? 422 : 200);
    }
}
