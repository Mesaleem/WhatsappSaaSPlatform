<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Services\Batches\RecipientFileParser;
use App\Services\Crm\ContactService;
use App\Support\PhoneNumberNormalizer;
use App\Support\TabularExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 2026-12-02 (owner request) — CRM contacts from an Excel (.xlsx) or CSV file.
 *
 *   GET  /api/crm/contacts/import-template   the sample Excel file (?format=csv for CSV)
 *   POST /api/crm/contacts/import            file (≤ 2 MB, ≤ MAX_ROWS rows)
 *
 * Columns (header row, any order, case-insensitive): phone*, name, email, designation,
 * preferred_channel (whatsapp | email | phone), opted_out (yes | no).
 *
 * Creation goes through ContactService::create() (→ ContactResolver), the same path as
 * POST /crm/contacts, so the phone is normalized once and unique(account_id, phone_number) holds.
 *
 * DUPLICATES (a phone this account already has, or a phone repeated in the file) are never created
 * twice. The existing contact is UPDATED ONLY WHERE IT IS BLANK — name, email, designation, preferred
 * channel — and nothing a person curated is overwritten; it is counted in `updated` when something
 * was filled and in `skipped` when there was nothing new.
 *
 * CONSENT: the file can opt a contact OUT (opted_out = yes stamps opted_out_at), never back in, and
 * it never sets marketing_opt_in — a spreadsheet is not the person's consent.
 * (No per-account contact limit exists in ContactService / ContactResolver today; if one is added
 * there, this import inherits it, because every new row goes through ContactService::create().)
 */
class CrmContactImportController extends Controller
{
    use ResolvesTenantAccount;

    public const MAX_ROWS = 1000;

    private const COLUMNS = [
        'phone' => ['phone', 'phone_number', 'mobile', 'mobile_number', 'number', 'whatsapp', 'whatsapp_number'],
        'name' => ['name', 'full_name', 'contact_name', 'customer_name'],
        'email' => ['email', 'email_address', 'e_mail'],
        'designation' => ['designation', 'title', 'job_title', 'role'],
        'preferred_channel' => ['preferred_channel', 'channel'],
        'opted_out' => ['opted_out', 'opt_out', 'unsubscribed'],
    ];

    private const TEMPLATE_HEADERS = ['phone', 'name', 'email', 'designation', 'preferred_channel', 'opted_out'];

    private const SAMPLE = [
        ['919876500001', 'Ravi Kumar', 'ravi@example.com', 'Purchase Manager', 'whatsapp', 'no'],
        ['919876500002', 'Meena Iyer', '', '', 'phone', ''],
        ['919876500003', 'Arjun Rao', 'arjun@example.com', 'Owner', 'email', 'yes'],
    ];

    public function __construct(private readonly ContactService $contacts)
    {
    }

    public function template(Request $request): Response
    {
        $this->requireAccount($request);

        return TabularExport::template($request, 'crm-contacts-import-sample', self::TEMPLATE_HEADERS, self::SAMPLE, 'Contacts');
    }

    public function import(Request $request, RecipientFileParser $parser): JsonResponse
    {
        $account = $this->requireAccount($request);
        $request->validate(
            ['file' => ['required', 'file', 'max:2048', 'mimes:xlsx,csv,txt']],
            ['file.mimes' => 'Upload the Excel (.xlsx) or .csv file — download the sample to see the columns.'],
        );

        $file = $request->file('file');
        $ext = strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension() ?: 'csv'));
        $rows = $parser->rows($file->getRealPath(), $ext === 'xlsx' ? 'xlsx' : 'csv');
        if (count($rows) < 2) {
            return response()->json(['message' => 'The file has no contacts. The first row must name the columns — download the sample file to see them.', 'error_code' => 'EMPTY_FILE'], 422);
        }
        if (count($rows) > self::MAX_ROWS + 1) {
            return response()->json(['message' => 'At most '.number_format(self::MAX_ROWS).' contacts per file.', 'error_code' => 'TOO_MANY_ROWS'], 422);
        }

        $header = array_map(fn ($h) => trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string) $h))), '_'), $rows[0]);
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
            return response()->json(['message' => 'No phone column found. Name one column "phone" — download the sample file to see the columns.', 'error_code' => 'NO_PHONE_COLUMN'], 422);
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];

        foreach (array_slice($rows, 1) as $i => $cells) {
            $line = $i + 2; // spreadsheet line number (the header is line 1)
            if (implode('', array_map(fn ($c) => trim((string) $c), $cells)) === '') {
                continue;
            }
            $value = fn (string $field) => isset($index[$field]) ? trim((string) ($cells[$index[$field]] ?? '')) : '';

            try {
                $row = $this->validRow($value);
                $existing = Contact::query()->forAccount($account->id)->where('phone_number', $row['phone'])->first();

                if ($existing === null) {
                    ['contact' => $contact] = $this->contacts->create($account, [
                        'phone_number' => $row['phone'],
                        'name' => $row['name'],
                        'email' => $row['email'],
                    ]);
                    $extra = array_filter([
                        'designation' => $row['designation'],
                        'preferred_channel' => $row['preferred_channel'],
                    ], fn ($v) => $v !== null) + ($row['opted_out'] ? ['opted_out' => true] : []);
                    if ($extra !== []) {
                        $this->contacts->update($contact, $extra);
                    }
                    $created++;

                    continue;
                }

                // Blank-only fill: never overwrite what the account already has; opt-out is one-way.
                $fill = [];
                foreach (['name', 'email', 'designation', 'preferred_channel'] as $field) {
                    if ($row[$field] !== null && blank($existing->{$field})) {
                        $fill[$field] = $row[$field];
                    }
                }
                if ($row['opted_out'] && $existing->opted_out_at === null) {
                    $fill['opted_out'] = true;
                }
                if ($fill === []) {
                    $skipped++;
                } else {
                    $this->contacts->update($existing, $fill);
                    $updated++;
                }
            } catch (ValidationException $e) {
                $errors[] = ['line' => $line, 'message' => (string) collect($e->errors())->flatten()->first()];
            } catch (Throwable $e) {
                report($e);
                $errors[] = ['line' => $line, 'message' => 'This row could not be saved.'];
            }
        }

        $failed = count($errors);

        return response()->json([
            'message' => "{$created} contact(s) created"
                .($updated ? ", {$updated} existing contact(s) updated (blank fields filled, nothing overwritten)" : '')
                .($skipped ? ", {$skipped} skipped (already in the CRM, nothing new)" : '')
                .($failed ? ", {$failed} row(s) need attention" : '').'.',
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'failed' => $failed,
            'errors' => array_slice($errors, 0, 200),
        ], $failed > 0 && $created === 0 && $updated === 0 && $skipped === 0 ? 422 : 200);
    }

    /**
     * @param  callable(string): string  $value
     * @return array{phone: string, name: ?string, email: ?string, designation: ?string, preferred_channel: ?string, opted_out: bool}
     */
    private function validRow(callable $value): array
    {
        $phone = PhoneNumberNormalizer::normalize($value('phone'));
        if (! preg_match('/^[0-9]{10,15}$/', $phone)) {
            throw ValidationException::withMessages(['phone' => ['A valid phone number (10–15 digits, with the country code) is required.']]);
        }

        $email = $value('email');
        if ($email !== '' && (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255)) {
            throw ValidationException::withMessages(['email' => ["\"{$email}\" is not a valid email address."]]);
        }

        $channel = strtolower($value('preferred_channel'));
        if ($channel !== '' && ! in_array($channel, ['whatsapp', 'email', 'phone'], true)) {
            throw ValidationException::withMessages(['preferred_channel' => ['preferred_channel must be whatsapp, email or phone.']]);
        }

        $optOut = strtolower($value('opted_out'));
        if (! in_array($optOut, ['', 'yes', 'no', 'y', 'n', 'true', 'false', '1', '0'], true)) {
            throw ValidationException::withMessages(['opted_out' => ['opted_out must be yes or no.']]);
        }

        $name = $value('name');

        return [
            'phone' => $phone,
            'name' => $name !== '' ? mb_substr($name, 0, 255) : null,
            'email' => $email !== '' ? $email : null,
            'designation' => $value('designation') !== '' ? mb_substr($value('designation'), 0, 100) : null,
            'preferred_channel' => $channel !== '' ? $channel : null,
            'opted_out' => in_array($optOut, ['yes', 'y', 'true', '1'], true),
        ];
    }
}
