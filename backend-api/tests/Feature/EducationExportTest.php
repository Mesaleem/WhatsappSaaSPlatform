<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AccountIndustry;
use App\Models\Capability;
use App\Models\Education\EducationGroup;
use App\Models\Education\EducationStudent;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Education\EducationGroupService;
use App\Services\Education\EducationStudentService;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * 2026-12-02 — Education exports (CSV / Excel) through the real routes and the real industry guard:
 * students, admission enquiries, fees due, fee payments, the attendance register and a test's marks.
 */
class EducationExportTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/industry/education';

    private const EVIL = "=cmd|' /C calc'!A0";

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        Carbon::setTestNow('2026-11-20 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ fixtures

    private function grant(Account $account, string $slug): void
    {
        AccountEntitlement::firstOrCreate(
            ['account_id' => $account->id, 'capability_id' => Capability::where('slug', $slug)->firstOrFail()->id],
            ['source' => 'manual_grant'],
        );
    }

    private function school(bool $education = true, bool $billing = true, bool $industry = true): Account
    {
        $account = Account::factory()->create();
        Subscription::factory()->create(['account_id' => $account->id]);
        if ($education) {
            $this->grant($account, 'industry_education');
        }
        if ($billing) {
            $this->grant($account, 'billing_collections');
        }
        if ($industry) {
            AccountIndustry::create(['account_id' => $account->id, 'industry' => 'education', 'subtype' => 'school']);
        }

        return $account->fresh();
    }

    private function userOf(Account $account, string $role = 'admin'): User
    {
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function group(Account $account, string $name = 'Class 10 A'): EducationGroup
    {
        return app(EducationGroupService::class)->create($account, ['name' => $name]);
    }

    private function student(Account $account, string $name, string $phone, array $groupIds = [], array $extra = [], string $parent = 'Rakesh', ?string $parentPhone = null): EducationStudent
    {
        return app(EducationStudentService::class)->create($account, [
            'name' => $name, 'phone_number' => $phone, 'group_ids' => $groupIds,
            'guardians' => [['name' => $parent, 'phone_number' => $parentPhone ?? '91'.substr($phone, -8).'99', 'relationship' => 'parent']],
        ] + $extra);
    }

    /** @return list<list<string>> rows of a CSV download, header first, BOM removed */
    private function csv(TestResponse $response): array
    {
        $response->assertOk();
        $this->assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        $body = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $h = fopen('php://memory', 'r+');
        fwrite($h, substr($body, 3));
        rewind($h);
        $rows = [];
        while (($row = fgetcsv($h, null, ',', '"', '\\')) !== false) {
            $rows[] = $row;
        }
        fclose($h);

        return $rows;
    }

    /** Every row (after the header) as header => value. @return list<array<string, string>> */
    private function records(TestResponse $response): array
    {
        $rows = $this->csv($response);
        $header = array_shift($rows);

        return array_map(fn ($r) => array_combine($header, $r), $rows);
    }

    /** The text of every XML part of an .xlsx download. */
    private function xlsxText(TestResponse $response): string
    {
        $response->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('.xlsx', (string) $response->headers->get('Content-Disposition'));
        $content = $response->baseResponse->getContent();
        $this->assertStringStartsWith('PK', $content);
        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $content);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file) === true);
        $text = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $text .= $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($file);

        return html_entity_decode($text, ENT_QUOTES | ENT_XML1);
    }

    /** One school with a class, three students, fees, payments, attendance and a test; plus a foreign school. */
    private function world(): array
    {
        $school = $this->school();
        $admin = $this->userOf($school);
        $class = $this->group($school, 'Class 10 A');
        $other = $this->group($school, 'Class 9 B');
        $asha = $this->student($school, 'Asha Verma', '919800000001', [$class->id], ['admission_number' => 'ADM-001'], 'Sunita Verma', '919811111111');
        $evil = $this->student($school, self::EVIL, '919800000002', [$class->id], ['admission_number' => 'ADM-002']);
        $ravi = $this->student($school, 'Ravi Kumar', '919800000003', [$other->id], ['admission_number' => 'ADM-003', 'status' => 'inactive']);

        $foreign = $this->school();
        $foreignAdmin = $this->userOf($foreign);
        $foreignClass = $this->group($foreign, 'Foreign Class');
        $foreignStudent = $this->student($foreign, 'Zed Foreign', '919800000009', [$foreignClass->id], ['admission_number' => 'F-1']);

        return compact('school', 'admin', 'class', 'other', 'asha', 'evil', 'ravi', 'foreign', 'foreignAdmin', 'foreignClass', 'foreignStudent');
    }

    // ================================================================== students

    public function test_students_export_has_parents_batches_and_respects_filters(): void
    {
        $w = $this->world();

        $rows = $this->records($this->actingAs($w['admin'])->get(self::BASE.'/students/export'));
        $this->assertSame(["'".self::EVIL, 'Asha Verma', 'Ravi Kumar'], array_column($rows, 'Student name'), 'all students, sorted by name ("=" sorts before letters), the formula escaped');
        $asha = $rows[1];
        $this->assertSame('ADM-001', $asha['Admission no.']);
        $this->assertSame('Class 10 A', $asha['Classes / batches']);
        $this->assertSame('Sunita Verma', $asha['Parent / guardian name']);
        $this->assertSame('919811111111', $asha['Parent / guardian phone']);
        $this->assertSame('parent', $asha['Relationship']);
        $this->assertSame('active', $asha['Status']);

        $byGroup = $this->records($this->actingAs($w['admin'])->get(self::BASE.'/students/export?group_id='.$w['other']->id));
        $this->assertSame(['Ravi Kumar'], array_column($byGroup, 'Student name'));
        $byStatus = $this->records($this->actingAs($w['admin'])->get(self::BASE.'/students/export?status=active'));
        $this->assertSame(["'".self::EVIL, 'Asha Verma'], array_column($byStatus, 'Student name'));
        $bySearch = $this->records($this->actingAs($w['admin'])->get(self::BASE.'/students/export?search=ADM-003'));
        $this->assertSame(['Ravi Kumar'], array_column($bySearch, 'Student name'));

        $this->actingAs($w['admin'])->getJson(self::BASE.'/students/export?status=nope')->assertStatus(422);
        $this->actingAs($w['admin'])->getJson(self::BASE.'/students/export?format=pdf')->assertStatus(422);

        $xlsx = $this->xlsxText($this->actingAs($w['admin'])->get(self::BASE.'/students/export?format=xlsx'));
        $this->assertStringContainsString('Sunita Verma', $xlsx);
        $this->assertStringContainsString("'".self::EVIL, $xlsx);
        $this->assertStringNotContainsString('Zed Foreign', $xlsx);
    }

    public function test_students_export_is_tenant_scoped_including_for_a_super_admin(): void
    {
        $w = $this->world();

        $names = array_column($this->records($this->actingAs($w['admin'])->get(self::BASE.'/students/export')), 'Student name');
        $this->assertNotContains('Zed Foreign', $names);
        $foreignNames = array_column($this->records($this->actingAs($w['foreignAdmin'])->get(self::BASE.'/students/export')), 'Student name');
        $this->assertSame(['Zed Foreign'], $foreignNames);
        // Filtering by another school's class gives nothing of theirs.
        $this->assertSame([], $this->records($this->actingAs($w['admin'])->get(self::BASE.'/students/export?group_id='.$w['foreignClass']->id)));

        $super = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $super->assignRole('super_admin');
        $this->actingAs($super)->getJson(self::BASE.'/students/export')->assertStatus(422);
        $this->assertSame(['Zed Foreign'], array_column($this->records($this->actingAs($super)->get(self::BASE.'/students/export?account_id='.$w['foreign']->id)), 'Student name'));
    }

    // ================================================================== enquiries

    public function test_enquiries_export_with_status_filter_tenant_scope_and_xlsx(): void
    {
        $w = $this->world();
        $first = $this->actingAs($w['admin'])->postJson(self::BASE.'/enquiries', ['student_name' => 'Meera', 'parent_name' => 'Anil', 'phone_number' => '919822222221', 'group_id' => $w['class']->id, 'message' => 'Fees?'])->assertCreated()->json('data.id');
        $this->actingAs($w['admin'])->postJson(self::BASE.'/enquiries', ['student_name' => self::EVIL, 'parent_name' => 'Bina', 'phone_number' => '919822222222'])->assertCreated();
        $this->actingAs($w['foreignAdmin'])->postJson(self::BASE.'/enquiries', ['student_name' => 'Foreign Kid', 'parent_name' => 'Foreign Parent', 'phone_number' => '919822222229'])->assertCreated();
        $this->actingAs($w['admin'])->postJson(self::BASE."/enquiries/{$first}/status", ['status' => 'contacted'])->assertOk();

        $rows = $this->records($this->actingAs($w['admin'])->get(self::BASE.'/enquiries/export'));
        $this->assertSame(["'".self::EVIL, 'Meera'], array_column($rows, 'Student name'), 'newest first, formula escaped, no foreign enquiry');
        $this->assertSame('Anil', $rows[1]['Parent name']);
        $this->assertSame('919822222221', $rows[1]['Parent phone']);
        $this->assertSame('Class 10 A', $rows[1]['Class / batch wanted']);
        $this->assertSame('Contacted', $rows[1]['Status']);

        $this->assertSame(['Meera'], array_column($this->records($this->actingAs($w['admin'])->get(self::BASE.'/enquiries/export?status=contacted')), 'Student name'));
        $this->assertSame([], $this->records($this->actingAs($w['admin'])->get(self::BASE.'/enquiries/export?status=converted')));

        $xlsx = $this->xlsxText($this->actingAs($w['admin'])->get(self::BASE.'/enquiries/export?format=xlsx'));
        $this->assertStringContainsString('Meera', $xlsx);
        $this->assertStringNotContainsString('Foreign Kid', $xlsx);
    }

    // ================================================================== fees

    /** Tuition 5000 due in the past (Asha pays 2000 → overdue), Books 1000 future (Asha paid in full), Evil's tuition pending. */
    private function fees(array $w): array
    {
        $admin = $w['admin'];
        $tuition = $this->actingAs($admin)->postJson(self::BASE.'/fee-items', ['name' => 'Tuition', 'amount' => '5000.00'])->assertCreated()->json('data.id');
        $books = $this->actingAs($admin)->postJson(self::BASE.'/fee-items', ['name' => 'Books', 'amount' => '1000.00'])->assertCreated()->json('data.id');
        $exam = $this->actingAs($admin)->postJson(self::BASE.'/fee-items', ['name' => 'Exam fee', 'amount' => '300.00'])->assertCreated()->json('data.id');

        $ashaTuition = $this->actingAs($admin)->postJson(self::BASE."/students/{$w['asha']->id}/fees", ['charge_item_id' => $tuition, 'due_date' => '2026-11-01'])->assertCreated()->json('data.id');
        $ashaBooks = $this->actingAs($admin)->postJson(self::BASE."/students/{$w['asha']->id}/fees", ['charge_item_id' => $books, 'due_date' => '2026-12-15'])->assertCreated()->json('data.id');
        $evilTuition = $this->actingAs($admin)->postJson(self::BASE."/students/{$w['evil']->id}/fees", ['charge_item_id' => $tuition, 'due_date' => '2026-12-10'])->assertCreated()->json('data.id');
        $raviExam = $this->actingAs($admin)->postJson(self::BASE."/students/{$w['ravi']->id}/fees", ['charge_item_id' => $exam, 'due_date' => '2026-12-20'])->assertCreated()->json('data.id');
        $this->actingAs($admin)->postJson(self::BASE."/students/{$w['ravi']->id}/fees/{$raviExam}/cancel", [])->assertOk();

        $this->actingAs($admin)->postJson(self::BASE."/students/{$w['asha']->id}/fees/{$ashaTuition}/payments", ['amount' => '2000.00', 'payment_date' => '2026-11-05', 'payment_method' => 'upi', 'reference' => 'UPI-1'])->assertCreated();
        $this->actingAs($admin)->postJson(self::BASE."/students/{$w['asha']->id}/fees/{$ashaBooks}/payments", ['amount' => '1000.00', 'payment_date' => '2026-11-10', 'payment_method' => 'cash'])->assertCreated();
        $this->actingAs($admin)->postJson(self::BASE."/students/{$w['evil']->id}/fees/{$evilTuition}/payments", ['amount' => '500.00', 'payment_date' => '2026-11-15', 'payment_method' => 'cash'])->assertCreated();

        // The foreign school has a charge and a payment too.
        $fa = $w['foreignAdmin'];
        $fItem = $this->actingAs($fa)->postJson(self::BASE.'/fee-items', ['name' => 'Foreign Fee', 'amount' => '777.00'])->assertCreated()->json('data.id');
        $fFee = $this->actingAs($fa)->postJson(self::BASE."/students/{$w['foreignStudent']->id}/fees", ['charge_item_id' => $fItem])->assertCreated()->json('data.id');
        $this->actingAs($fa)->postJson(self::BASE."/students/{$w['foreignStudent']->id}/fees/{$fFee}/payments", ['amount' => '100.00', 'payment_date' => '2026-11-05', 'payment_method' => 'upi'])->assertCreated();

        return compact('ashaTuition', 'ashaBooks', 'evilTuition');
    }

    public function test_fees_due_export_matches_the_ledger_and_filters(): void
    {
        $w = $this->world();
        $f = $this->fees($w);

        $rows = $this->records($this->actingAs($w['admin'])->get(self::BASE.'/fee-dues/export'));
        $this->assertCount(3, $rows, 'the cancelled charge and the foreign school are left out');
        $this->assertSame(['Tuition', "'".self::EVIL, 'Books'], [$rows[0]['Fee'], $rows[1]['Student'], $rows[2]['Fee']], 'oldest due first');
        $this->assertSame(['Asha Verma', 'ADM-001', '2026-11-01', '5000.00', '2000.00', '3000.00', 'overdue', 'Class 10 A'],
            [$rows[0]['Student'], $rows[0]['Admission no.'], $rows[0]['Due date'], $rows[0]['Amount'], $rows[0]['Paid'], $rows[0]['Outstanding'], $rows[0]['Status'], $rows[0]['Classes / batches']]);
        $this->assertSame(['500.00', '4500.00', 'partially_paid'], [$rows[1]['Paid'], $rows[1]['Outstanding'], $rows[1]['Status']]);
        $this->assertSame(['1000.00', '0.00', 'paid'], [$rows[2]['Paid'], $rows[2]['Outstanding'], $rows[2]['Status']]);

        // Same numbers as the student's ledger on screen.
        $ledger = collect($this->actingAs($w['admin'])->getJson(self::BASE."/students/{$w['asha']->id}/fees")->assertOk()->json('data'))->keyBy('id');
        $this->assertSame($ledger[$f['ashaTuition']]['outstanding'], $rows[0]['Outstanding']);
        $this->assertSame($ledger[$f['ashaBooks']]['amount_paid'], $rows[2]['Paid']);

        $this->assertSame(['overdue'], array_column($this->records($this->actingAs($w['admin'])->get(self::BASE.'/fee-dues/export?status=overdue')), 'Status'));
        $this->assertSame(['Books'], array_column($this->records($this->actingAs($w['admin'])->get(self::BASE.'/fee-dues/export?status=paid')), 'Fee'));
        $this->assertSame([], $this->records($this->actingAs($w['admin'])->get(self::BASE.'/fee-dues/export?status=pending')));
        $this->assertCount(3, $this->records($this->actingAs($w['admin'])->get(self::BASE.'/fee-dues/export?group_id='.$w['class']->id)));
        $this->assertSame([], $this->records($this->actingAs($w['admin'])->get(self::BASE.'/fee-dues/export?group_id='.$w['other']->id)));
        $this->actingAs($w['admin'])->getJson(self::BASE.'/fee-dues/export?group_id='.$w['foreignClass']->id)->assertNotFound();
        $this->actingAs($w['admin'])->getJson(self::BASE.'/fee-dues/export?status=open')->assertStatus(422);

        $xlsx = $this->xlsxText($this->actingAs($w['admin'])->get(self::BASE.'/fee-dues/export?format=xlsx'));
        $this->assertStringContainsString('3000.00', $xlsx);
        $this->assertStringContainsString("'".self::EVIL, $xlsx);
        $this->assertStringNotContainsString('Foreign Fee', $xlsx);
    }

    public function test_fee_dues_export_runs_a_fixed_number_of_queries(): void
    {
        $w = $this->world();
        $this->fees($w);
        $count = function () use ($w): int {
            \DB::flushQueryLog();
            \DB::enableQueryLog();
            $this->records($this->actingAs($w['admin'])->get(self::BASE.'/fee-dues/export'));
            $n = count(\DB::getQueryLog());
            \DB::disableQueryLog();

            return $n;
        };
        $before = $count();
        // Ten more students with a charge each must not add queries per row.
        $item = $this->actingAs($w['admin'])->postJson(self::BASE.'/fee-items', ['name' => 'Bus', 'amount' => '10.00'])->json('data.id');
        for ($i = 10; $i < 20; $i++) {
            $s = $this->student($w['school'], "Extra {$i}", '9198000000'.$i, [$w['class']->id]);
            $this->actingAs($w['admin'])->postJson(self::BASE."/students/{$s->id}/fees", ['charge_item_id' => $item])->assertCreated();
        }
        $this->assertSame($before, $count());
    }

    public function test_payments_export_with_filters_and_tenant_scope(): void
    {
        $w = $this->world();
        $this->fees($w);

        $rows = $this->records($this->actingAs($w['admin'])->get(self::BASE.'/fee-payments/export'));
        $this->assertSame(['2026-11-15', '2026-11-10', '2026-11-05'], array_column($rows, 'Payment date'), 'newest first, no foreign payment');
        $this->assertSame(["'".self::EVIL, 'ADM-002', '500.00', 'cash', 'Tuition'], [$rows[0]['Student'], $rows[0]['Admission no.'], $rows[0]['Amount'], $rows[0]['Method'], $rows[0]['Fee']]);
        $this->assertSame('UPI-1', $rows[2]['Reference']);

        $this->assertSame(['2026-11-05'], array_column($this->records($this->actingAs($w['admin'])->get(self::BASE.'/fee-payments/export?payment_method=upi')), 'Payment date'));
        $this->assertSame(['2026-11-10'], array_column($this->records($this->actingAs($w['admin'])->get(self::BASE.'/fee-payments/export?from=2026-11-06&to=2026-11-12')), 'Payment date'));
        $this->assertSame(['2026-11-15'], array_column($this->records($this->actingAs($w['admin'])->get(self::BASE.'/fee-payments/export?student_id='.$w['evil']->id)), 'Payment date'));
        $this->actingAs($w['admin'])->getJson(self::BASE.'/fee-payments/export?student_id='.$w['foreignStudent']->id)->assertNotFound();
        $this->actingAs($w['admin'])->getJson(self::BASE.'/fee-payments/export?from=05-11-2026')->assertStatus(422);

        $foreign = $this->records($this->actingAs($w['foreignAdmin'])->get(self::BASE.'/fee-payments/export'));
        $this->assertSame(['Zed Foreign'], array_column($foreign, 'Student'));

        $xlsx = $this->xlsxText($this->actingAs($w['admin'])->get(self::BASE.'/fee-payments/export?format=xlsx'));
        $this->assertStringContainsString('UPI-1', $xlsx);
        $this->assertStringNotContainsString('Zed Foreign', $xlsx);
    }

    // ================================================================== attendance

    public function test_attendance_register_is_a_student_by_date_grid_with_totals(): void
    {
        $w = $this->world();
        $put = fn (string $date, array $marks) => $this->actingAs($w['admin'])->putJson(self::BASE."/groups/{$w['class']->id}/attendance", [
            'date' => $date, 'records' => array_map(fn ($id, $s) => ['student_id' => $id, 'status' => $s], array_keys($marks), $marks),
        ])->assertOk();
        $put('2026-11-02', [$w['asha']->id => 'present', $w['evil']->id => 'absent']);
        $put('2026-11-03', [$w['asha']->id => 'late', $w['evil']->id => 'present']);
        $put('2026-11-04', [$w['asha']->id => 'absent']);
        $put('2026-10-30', [$w['asha']->id => 'present']); // outside the range
        // The foreign school marks its own class on the same day.
        $this->actingAs($w['foreignAdmin'])->putJson(self::BASE."/groups/{$w['foreignClass']->id}/attendance", ['date' => '2026-11-02', 'records' => [['student_id' => $w['foreignStudent']->id, 'status' => 'present']]])->assertOk();

        $url = self::BASE."/groups/{$w['class']->id}/attendance/export?from=2026-11-01&to=2026-11-30";
        $rows = $this->csv($this->actingAs($w['admin'])->get($url));
        $this->assertSame(['Student', 'Admission no.', '2026-11-02', '2026-11-03', '2026-11-04', 'Present', 'Absent', 'Late', 'Attendance %'], $rows[0]);
        $this->assertSame(["'".self::EVIL, 'ADM-002', 'A', 'P', '', '1', '1', '0', '50'], $rows[1]);
        $this->assertSame(['Asha Verma', 'ADM-001', 'P', 'L', 'A', '1', '1', '1', '66.7'], $rows[2]);
        $this->assertCount(3, $rows);

        $xlsx = $this->xlsxText($this->actingAs($w['admin'])->get($url.'&format=xlsx'));
        $this->assertStringContainsString('2026-11-03', $xlsx);
        $this->assertStringContainsString("'".self::EVIL, $xlsx);

        // Range rules.
        $this->actingAs($w['admin'])->getJson(self::BASE."/groups/{$w['class']->id}/attendance/export?from=2026-01-01&to=2027-01-02")->assertStatus(422)->assertJsonValidationErrors('to');
        $this->actingAs($w['admin'])->get(self::BASE."/groups/{$w['class']->id}/attendance/export?from=2026-01-01&to=2027-01-01")->assertOk(); // 366 days
        $this->actingAs($w['admin'])->getJson(self::BASE."/groups/{$w['class']->id}/attendance/export?from=2026-11-10&to=2026-11-01")->assertStatus(422);
        $this->actingAs($w['admin'])->getJson(self::BASE."/groups/{$w['class']->id}/attendance/export")->assertStatus(422);

        // Another school's class is a 404, and theirs never shows ours.
        $this->actingAs($w['admin'])->getJson(self::BASE."/groups/{$w['foreignClass']->id}/attendance/export?from=2026-11-01&to=2026-11-30")->assertNotFound();
        $foreign = $this->csv($this->actingAs($w['foreignAdmin'])->get(self::BASE."/groups/{$w['foreignClass']->id}/attendance/export?from=2026-11-01&to=2026-11-30"));
        $this->assertSame(['Zed Foreign', 'F-1', 'P', '1', '0', '0', '100'], $foreign[1]);
        $this->assertCount(2, $foreign);
    }

    public function test_a_student_who_left_the_class_keeps_their_marks_in_the_register(): void
    {
        $w = $this->world();
        $this->actingAs($w['admin'])->putJson(self::BASE."/groups/{$w['class']->id}/attendance", ['date' => '2026-11-02', 'records' => [['student_id' => $w['evil']->id, 'status' => 'present']]])->assertOk();
        $this->actingAs($w['admin'])->putJson(self::BASE."/students/{$w['evil']->id}/groups", ['group_ids' => []])->assertOk();

        $rows = $this->records($this->actingAs($w['admin'])->get(self::BASE."/groups/{$w['class']->id}/attendance/export?from=2026-11-01&to=2026-11-30"));
        $this->assertSame(["'".self::EVIL, 'Asha Verma'], array_column($rows, 'Student'));
        $this->assertSame(['P', ''], array_column($rows, '2026-11-02'));
    }

    // ================================================================== exam results

    public function test_exam_results_export_and_tenant_scope(): void
    {
        $w = $this->world();
        $exam = $this->actingAs($w['admin'])->postJson(self::BASE.'/exams', ['group_id' => $w['class']->id, 'name' => 'Unit Test 1', 'subject' => 'Maths', 'exam_date' => '2026-11-10', 'max_marks' => 50])->assertCreated()->json('data.id');
        $this->actingAs($w['admin'])->putJson(self::BASE."/exams/{$exam}/results", ['records' => [
            ['student_id' => $w['asha']->id, 'marks' => 42, 'remarks' => 'Good work'],
            ['student_id' => $w['evil']->id, 'absent' => true],
        ]])->assertOk();
        $foreignExam = $this->actingAs($w['foreignAdmin'])->postJson(self::BASE.'/exams', ['group_id' => $w['foreignClass']->id, 'name' => 'Foreign Test', 'exam_date' => '2026-11-10', 'max_marks' => 10])->assertCreated()->json('data.id');

        $response = $this->actingAs($w['admin'])->get(self::BASE."/exams/{$exam}/results/export");
        $this->assertStringContainsString('results-Unit-Test-1-2026-11-10', (string) $response->headers->get('Content-Disposition'));
        $rows = $this->records($response);
        $this->assertSame(["'".self::EVIL, 'ADM-002', '', '50', '', 'Yes', ''], array_values($rows[0]));
        $this->assertSame(['Asha Verma', 'ADM-001', '42', '50', '84', 'No', 'Good work'], array_values($rows[1]));
        $this->assertCount(2, $rows);

        $xlsx = $this->xlsxText($this->actingAs($w['admin'])->get(self::BASE."/exams/{$exam}/results/export?format=xlsx"));
        $this->assertStringContainsString('Good work', $xlsx);
        $this->assertStringContainsString("'".self::EVIL, $xlsx);

        $this->actingAs($w['admin'])->getJson(self::BASE."/exams/{$foreignExam}/results/export")->assertNotFound();
        $this->actingAs($w['foreignAdmin'])->getJson(self::BASE."/exams/{$exam}/results/export")->assertNotFound();
    }

    // ================================================================== guards

    /** @return list<string> every export URL, for a school that has one class, one student and one test */
    private function exportUrls(Account $account, User $admin, bool $withExam = true): array
    {
        $class = $this->group($account, 'G');
        $urls = [
            '/students/export',
            '/enquiries/export',
            "/groups/{$class->id}/attendance/export?from=2026-11-01&to=2026-11-30",
            '/fee-dues/export',
            '/fee-payments/export',
        ];
        if ($withExam) {
            $exam = \App\Models\Education\EducationExam::create(['account_id' => $account->id, 'group_id' => $class->id, 'name' => 'T', 'exam_date' => '2026-11-10', 'max_marks' => 10]);
            $urls[] = "/exams/{$exam->id}/results/export";
        }

        return $urls;
    }

    public function test_every_export_is_refused_without_the_education_plan_or_industry(): void
    {
        // Allowed when everything is in place.
        $ok = $this->school();
        $okAdmin = $this->userOf($ok);
        foreach ($this->exportUrls($ok, $okAdmin) as $url) {
            $this->actingAs($okAdmin)->get(self::BASE.$url)->assertOk();
        }

        // Plan without Education.
        $noPlan = $this->school(education: false);
        $noPlanAdmin = $this->userOf($noPlan);
        foreach ($this->exportUrls($noPlan, $noPlanAdmin) as $url) {
            $this->actingAs($noPlanAdmin)->getJson(self::BASE.$url)->assertForbidden()->assertJsonPath('error_code', 'CAPABILITY_NOT_ENTITLED');
        }

        // Education industry not assigned.
        $noIndustry = $this->school(industry: false);
        $noIndustryAdmin = $this->userOf($noIndustry);
        foreach ($this->exportUrls($noIndustry, $noIndustryAdmin) as $url) {
            $this->actingAs($noIndustryAdmin)->getJson(self::BASE.$url)->assertForbidden()->assertJsonPath('error_code', 'INDUSTRY_NOT_ASSIGNED');
        }

        // Industry modules switched off for the account.
        $off = $this->school();
        $offAdmin = $this->userOf($off);
        $off->forceFill(['allowed_modules' => array_values(array_diff(Account::MODULES, ['industry_modules']))])->save();
        foreach ($this->exportUrls($off, $offAdmin) as $url) {
            $this->actingAs($offAdmin)->getJson(self::BASE.$url)->assertForbidden()->assertJsonPath('error_code', 'MODULE_DISABLED');
        }
    }

    public function test_fee_exports_also_need_billing_collections_and_the_rest_do_not(): void
    {
        $school = $this->school(billing: false);
        $admin = $this->userOf($school);
        $urls = $this->exportUrls($school, $admin);
        foreach (['/fee-dues/export', '/fee-payments/export'] as $url) {
            $this->actingAs($admin)->getJson(self::BASE.$url)->assertForbidden()->assertJsonPath('error_code', 'CAPABILITY_NOT_ENTITLED');
        }
        foreach (array_diff($urls, ['/fee-dues/export', '/fee-payments/export']) as $url) {
            $this->actingAs($admin)->get(self::BASE.$url)->assertOk();
        }
    }

    public function test_a_role_without_view_education_cannot_export_and_a_viewer_can(): void
    {
        $school = $this->school();
        $admin = $this->userOf($school);
        $urls = $this->exportUrls($school, $admin);
        Role::firstOrCreate(['name' => 'edu_viewer', 'guard_name' => 'web'])->syncPermissions(['view-education']);
        Role::firstOrCreate(['name' => 'edu_none', 'guard_name' => 'web'])->syncPermissions(['view-analytics']);
        $viewer = $this->userOf($school, 'edu_viewer');
        $none = $this->userOf($school, 'edu_none');

        foreach ($urls as $url) {
            $this->actingAs($viewer)->get(self::BASE.$url)->assertOk();
            $this->actingAs($none)->getJson(self::BASE.$url)->assertForbidden()->assertJsonPath('error_code', 'PERMISSION_DENIED');
        }
    }
}
