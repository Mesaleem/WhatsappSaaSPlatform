<?php

namespace App\Http\Controllers\Api\Industry;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Education\EducationGroup;
use App\Services\Education\EducationGroupService;
use App\Services\Education\EducationStudentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Student import from an Excel (.xlsx) or CSV file (2026-10-19, owner request).
 *
 *   GET  /industry/education/students/import-template   the sample Excel file (?format=csv for CSV)
 *   POST /industry/education/students/import            file (≤ 2 MB, ≤ 1,000 rows)
 *
 * Columns (header row, any order, case-insensitive): student_name*, student_phone*, admission_number,
 * batch (class / batch name — created if it does not exist), parent_name, parent_phone*, relationship
 * (parent | guardian, default parent), admission_date (YYYY-MM-DD). Each row is its own save: a bad
 * row is reported with its line number and the others still import. A student whose admission number
 * already exists is reported, never duplicated.
 */
class EducationStudentImportController extends Controller
{
    use ResolvesTenantAccount;

    public const MAX_ROWS = 1000;

    private const COLUMNS = ['student_name', 'student_phone', 'admission_number', 'batch', 'parent_name', 'parent_phone', 'relationship', 'admission_date'];

    public function __construct(private readonly EducationStudentService $students, private readonly EducationGroupService $groups)
    {
    }

    private const SAMPLE = [
        ['Aarav Sharma', '9876500001', 'ADM-001', 'Class 10 - A', 'Rakesh Sharma', '9876500101', 'parent', '2026-06-01'],
        ['Diya Patel', '9876500002', 'ADM-002', 'Class 10 - A', 'Meena Patel', '9876500102', 'parent', '2026-06-01'],
        ['Kabir Khan', '9876500003', 'ADM-003', 'Class 12 - Maths', 'Imran Khan', '9876500103', 'guardian', ''],
    ];

    public function template(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () {
                $out = fopen('php://output', 'w');
                fputcsv($out, self::COLUMNS);
                foreach (self::SAMPLE as $row) {
                    fputcsv($out, $row);
                }
                fclose($out);
            }, 'students-import-sample.csv', ['Content-Type' => 'text/csv']);
        }

        return response(\App\Support\SimpleXlsxWriter::write([self::COLUMNS, ...self::SAMPLE], 'Students'), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="students-import-sample.xlsx"',
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $request->validate(['file' => ['required', 'file', 'max:2048', 'mimes:xlsx,csv,txt']], ['file.mimes' => 'Upload the Excel (.xlsx) or .csv file — download the sample to see the columns.']);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'csv');
        $rows = $this->read($file->getRealPath(), $ext === 'xlsx' ? 'xlsx' : 'csv');
        $groups = EducationGroup::query()->forAccount($account->id)->get()->keyBy(fn ($g) => mb_strtolower(trim($g->name)));
        $created = 0;
        $errors = [];

        foreach ($rows as $line => $row) {
            try {
                $groupIds = [];
                $batch = trim((string) ($row['batch'] ?? ''));
                if ($batch !== '') {
                    $key = mb_strtolower($batch);
                    if (! isset($groups[$key])) {
                        $groups[$key] = $this->groups->create($account, ['name' => $batch]);
                    }
                    $groupIds[] = $groups[$key]->id;
                }

                $guardians = [];
                if (trim((string) ($row['parent_phone'] ?? '')) !== '') {
                    $guardians[] = [
                        'name' => trim((string) ($row['parent_name'] ?? '')) ?: null,
                        'phone_number' => trim((string) $row['parent_phone']),
                        'relationship' => in_array(strtolower(trim((string) ($row['relationship'] ?? ''))), ['parent', 'guardian'], true) ? strtolower(trim($row['relationship'])) : 'parent',
                    ];
                }

                if (trim((string) ($row['student_name'] ?? '')) === '' || trim((string) ($row['student_phone'] ?? '')) === '') {
                    throw ValidationException::withMessages(['row' => ['student_name and student_phone are required.']]);
                }
                if ($guardians === []) {
                    throw ValidationException::withMessages(['row' => ['parent_phone is required — the alerts go to the parent.']]);
                }

                $this->students->create($account, array_filter([
                    'name' => trim((string) $row['student_name']),
                    'phone_number' => trim((string) $row['student_phone']),
                    'admission_number' => trim((string) ($row['admission_number'] ?? '')) ?: null,
                    'admission_date' => trim((string) ($row['admission_date'] ?? '')) ?: null,
                    'group_ids' => $groupIds,
                    'guardians' => $guardians,
                ], fn ($v) => $v !== null));
                $created++;
            } catch (ValidationException $e) {
                $errors[] = ['line' => $line, 'message' => collect($e->errors())->flatten()->first()];
            } catch (Throwable $e) {
                report($e);
                $errors[] = ['line' => $line, 'message' => 'This row could not be saved.'];
            }
        }

        return response()->json([
            'message' => "{$created} student(s) imported".($errors ? ', '.count($errors).' row(s) need attention.' : '.'),
            'created' => $created,
            'failed' => count($errors),
            'errors' => array_slice($errors, 0, 200),
        ], $created > 0 || $errors === [] ? 200 : 422);
    }

    /** @return array<int, array<string, string>> line number => row keyed by known column */
    private function read(string $path, string $extension): array
    {
        // The same reader as the CRM lead and bulk-send imports (xlsx without a library; CSV with Excel's BOM).
        $all = app(\App\Services\Batches\RecipientFileParser::class)->rows($path, $extension);
        $header = array_map(fn ($h) => str_replace([' ', '-'], '_', mb_strtolower(trim((string) $h))), $all[0] ?? []);
        if (! in_array('student_name', $header, true)) {
            throw ValidationException::withMessages(['file' => ['The first row must be the column names — download the sample file to see them.']]);
        }

        $rows = [];
        foreach (array_slice($all, 1) as $i => $cells) {
            if (implode('', array_map(fn ($c) => trim((string) $c), $cells)) === '') {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw ValidationException::withMessages(['file' => ['At most '.self::MAX_ROWS.' students per file.']]);
            }
            $row = [];
            foreach ($header as $c => $name) {
                if (in_array($name, self::COLUMNS, true)) {
                    $row[$name] = trim((string) ($cells[$c] ?? ''));
                }
            }
            $rows[$i + 2] = $row; // spreadsheet line number (header is line 1)
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => ['The file has no student rows.']]);
        }

        return $rows;
    }
}
