<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AccountIndustry;
use App\Models\Capability;
use App\Models\Education\EducationAlert;
use App\Models\Education\EducationExam;
use App\Models\Education\EducationGroup;
use App\Models\Education\EducationStudent;
use App\Models\Invoice;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\WhatsAppSession;
use App\Services\Billing\InvoiceCreditService;
use App\Services\Education\EducationAlertService;
use App\Services\Education\EducationFeeService;
use App\Services\Education\EducationGroupService;
use App\Services\Education\EducationStudentService;
use App\Support\PlanCatalog;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 2026-10-19 — Education: WhatsApp alerts to parents (absent, fee reminder, fee paid, test results)
 * and student CSV import, through the real API and the real (QR) send path, faked at the HTTP edge.
 */
class EducationAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/industry/education';

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    private Account $school;

    private User $admin;

    private EducationGroup $batch;

    private EducationStudent $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        Http::fake(function (HttpRequest $r) {
            $this->sent[] = $r->data();

            return Http::response(['success' => true, 'message_id' => 'QR_'.uniqid()], 200);
        });

        $this->school = $this->school();
        $this->admin = User::factory()->create(['account_id' => $this->school->id, 'is_active' => true]);
        $this->admin->assignRole('admin');

        $this->batch = app(EducationGroupService::class)->create($this->school, ['name' => 'Class 10 A']);
        $this->student = app(EducationStudentService::class)->create($this->school, [
            'name' => 'Aarav Sharma', 'phone_number' => '919800000001', 'group_ids' => [$this->batch->id],
            'guardians' => [['name' => 'Rakesh Sharma', 'phone_number' => '919800000101', 'relationship' => 'parent']],
        ]);
    }

    private function school(): Account
    {
        $account = Account::factory()->create(['company_name' => 'Bright Future Coaching']);
        $p = PlanCatalog::find('growth');
        $invoice = Invoice::create([
            'account_id' => $account->id, 'invoice_number' => 'INV-'.uniqid(), 'plan_key' => 'growth', 'plan_label' => $p['label'],
            'amount' => $p['price'], 'tax_amount' => 0, 'total_amount' => $p['price'], 'currency' => 'INR', 'payment_gateway' => 'razorpay',
            'gateway_order_id' => 'order_'.uniqid(), 'status' => 'pending',
        ]);
        app(InvoiceCreditService::class)->markPaidAndCreditQuota($invoice->id, 'pay_'.uniqid());
        WhatsAppSession::create(['account_id' => $account->id, 'status' => 'connected']);
        foreach (['industry_education', 'billing_collections'] as $slug) {
            AccountEntitlement::firstOrCreate(['account_id' => $account->id, 'capability_id' => Capability::where('slug', $slug)->value('id')], ['source' => 'manual_grant']);
        }
        AccountIndustry::create(['account_id' => $account->id, 'industry' => 'education', 'subtype' => 'coaching']);

        return $account->fresh();
    }

    private function enable(array $settings): void
    {
        $this->actingAs($this->admin)->putJson(self::BASE.'/alerts/settings', $settings)->assertOk();
    }

    /** @return list<string> */
    private function messagesTo(string $phone): array
    {
        return collect($this->sent)->filter(fn ($d) => str_starts_with((string) ($d['to'] ?? ''), $phone))->pluck('message')->values()->all();
    }

    // ------------------------------------------------------------------ absent

    public function test_alerts_are_off_until_the_school_switches_them_on(): void
    {
        $this->actingAs($this->admin)->putJson(self::BASE."/groups/{$this->batch->id}/attendance", ['date' => '2026-10-16', 'records' => [['student_id' => $this->student->id, 'status' => 'absent']]])->assertOk();

        $this->assertSame([], $this->messagesTo('919800000101'));
        $this->assertSame(0, EducationAlert::count());
    }

    public function test_an_absent_student_s_parent_gets_one_whatsapp_per_day(): void
    {
        $this->enable(['absent' => ['enabled' => true]]);
        $sheet = ['date' => '2026-10-16', 'records' => [['student_id' => $this->student->id, 'status' => 'absent']]];

        $this->actingAs($this->admin)->putJson(self::BASE."/groups/{$this->batch->id}/attendance", $sheet)->assertOk();
        $this->actingAs($this->admin)->putJson(self::BASE."/groups/{$this->batch->id}/attendance", $sheet)->assertOk(); // saved again

        $messages = $this->messagesTo('919800000101');
        $this->assertCount(1, $messages);
        $this->assertSame('Dear Rakesh Sharma, Aarav Sharma was marked absent in Class 10 A on 16 Oct 2026. — Bright Future Coaching', $messages[0]);
        $this->assertSame([], $this->messagesTo('919800000001'), 'the student\'s own number is not messaged');
        $this->assertSame('sent', EducationAlert::sole()->status);

        // Late is only alerted when switched on.
        $this->actingAs($this->admin)->putJson(self::BASE."/groups/{$this->batch->id}/attendance", ['date' => '2026-10-17', 'records' => [['student_id' => $this->student->id, 'status' => 'late']]])->assertOk();
        $this->assertCount(1, $this->messagesTo('919800000101'));
    }

    // ------------------------------------------------------------------ fees

    private function fee(string $due, string $amount = '2500', string $name = 'Monthly Tuition Fee'): int
    {
        $fees = app(EducationFeeService::class);
        $item = $fees->createItem($this->school, ['name' => $name, 'amount' => $amount, 'frequency' => 'monthly']);

        return $fees->assign($this->school, $this->student, ['charge_item_id' => $item->id, 'due_date' => $due])->id;
    }

    public function test_a_recorded_payment_sends_a_receipt_with_the_balance(): void
    {
        $this->enable(['fee_paid' => ['enabled' => true]]);
        $feeId = $this->fee(Carbon::today()->addDays(10)->toDateString());

        $this->actingAs($this->admin)->postJson(self::BASE."/students/{$this->student->id}/fees/{$feeId}/payments", ['amount' => '1000', 'payment_date' => '2026-10-18', 'payment_method' => 'upi', 'idempotency_key' => 'pay-key-1'])->assertCreated();
        $this->actingAs($this->admin)->postJson(self::BASE."/students/{$this->student->id}/fees/{$feeId}/payments", ['amount' => '1000', 'payment_date' => '2026-10-18', 'payment_method' => 'upi', 'idempotency_key' => 'pay-key-1'])->assertOk(); // same payment again

        $messages = $this->messagesTo('919800000101');
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('received ₹1,000.00 towards Monthly Tuition Fee for Aarav Sharma on 18 Oct 2026. Balance: ₹1,500.00', $messages[0]);
    }

    public function test_fee_reminders_go_before_on_and_after_the_due_date_once_each(): void
    {
        $this->enable(['fee_reminder' => ['enabled' => true, 'days_before' => 3, 'on_due_date' => true, 'overdue_after_days' => 2]]);
        $this->fee(Carbon::today()->addDays(3)->toDateString());
        $this->fee(Carbon::today()->addDays(5)->toDateString(), '700', 'Exam Fee'); // no stage today

        $this->artisan('education:fee-reminders')->assertSuccessful();
        $this->artisan('education:fee-reminders')->assertSuccessful(); // a second run the same day

        $messages = $this->messagesTo('919800000101');
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Monthly Tuition Fee of ₹2,500.00 for Aarav Sharma is due on '.Carbon::today()->addDays(3)->format('d M Y'), $messages[0]);

        // A paid fee is never reminded.
        $paidId = $this->fee(Carbon::today()->toDateString(), '300', 'Books');
        app(EducationFeeService::class)->recordPayment($this->school, $this->student, $paidId, ['amount' => '300']);
        $this->assertSame(0, app(EducationAlertService::class)->sendFeeReminders($this->school)['sent']);
    }

    // ------------------------------------------------------------------ tests & results

    public function test_a_test_s_marks_are_saved_checked_and_sent_to_parents(): void
    {
        $examId = $this->actingAs($this->admin)->postJson(self::BASE.'/exams', ['group_id' => $this->batch->id, 'name' => 'Unit Test 1', 'subject' => 'Maths', 'exam_date' => '2026-10-15', 'max_marks' => 50])
            ->assertCreated()->json('data.id');

        $this->actingAs($this->admin)->postJson(self::BASE."/exams/{$examId}/send")->assertStatus(422); // no marks yet
        $this->actingAs($this->admin)->putJson(self::BASE."/exams/{$examId}/results", ['records' => [['student_id' => $this->student->id, 'marks' => 60]]])
            ->assertStatus(422)->assertJsonValidationErrors('records.0.marks');
        $this->actingAs($this->admin)->putJson(self::BASE."/exams/{$examId}/results", ['records' => [['student_id' => $this->student->id, 'marks' => 42, 'remarks' => 'Well done!']]])
            ->assertOk()->assertJsonPath('data.students.0.marks', 42);

        $this->actingAs($this->admin)->postJson(self::BASE."/exams/{$examId}/send")->assertStatus(202);
        $this->actingAs($this->admin)->postJson(self::BASE."/exams/{$examId}/send")->assertStatus(202); // pressed twice

        $messages = $this->messagesTo('919800000101');
        $this->assertCount(1, $messages);
        $this->assertSame('Dear Rakesh Sharma, Aarav Sharma scored 42/50 in Unit Test 1 (15 Oct 2026). Well done! — Bright Future Coaching', $messages[0]);
        $this->assertNotNull(EducationExam::find($examId)->results_sent_at);
        $this->actingAs($this->admin)->getJson(self::BASE.'/alerts?type=test_result')->assertOk()->assertJsonPath('data.0.student_name', 'Aarav Sharma');
    }

    // ------------------------------------------------------------------ settings + import

    public function test_a_template_must_belong_to_the_school(): void
    {
        $other = Account::factory()->create();
        $foreign = MessageTemplate::create(['account_id' => $other->id, 'template_code' => 'X1', 'title' => 'X', 'template_body' => 'Hi {{name}}', 'status' => 'approved']);

        $this->actingAs($this->admin)->putJson(self::BASE.'/alerts/settings', ['absent' => ['template_id' => $foreign->id]])->assertStatus(422);
        $this->actingAs($this->admin)->getJson(self::BASE.'/alerts/settings')->assertOk()
            ->assertJsonPath('data.absent.enabled', false)->assertJsonPath('data.test_result.enabled', true);
    }

    public function test_students_import_from_csv_with_batches_and_parents(): void
    {
        $csv = "\xEF\xBB\xBFstudent_name,student_phone,admission_number,batch,parent_name,parent_phone,relationship\n"
            ."Diya Patel,9876500002,ADM-002,Class 10 A,Meena Patel,9876500102,parent\n"
            ."Kabir Khan,9876500003,ADM-003,Class 12 Maths,Imran Khan,9876500103,\n"
            ."No Phone,,ADM-004,Class 10 A,,,\n";
        $file = UploadedFile::fake()->createWithContent('students.csv', $csv);

        $res = $this->actingAs($this->admin)->post(self::BASE.'/students/import', ['file' => $file], ['Accept' => 'application/json'])->assertOk();

        $res->assertJsonPath('created', 2)->assertJsonPath('failed', 1)->assertJsonPath('errors.0.line', 4);
        $this->assertSame(3, EducationStudent::where('account_id', $this->school->id)->count());
        $this->assertTrue(EducationGroup::where('account_id', $this->school->id)->where('name', 'Class 12 Maths')->exists(), 'a new batch is created');
        $kabir = EducationStudent::where('admission_number', 'ADM-003')->firstOrFail();
        $this->assertSame('Imran Khan', $kabir->guardians()->first()->contact->name);

        $this->assertStringContainsString('student_name,student_phone', $this->actingAs($this->admin)->get(self::BASE.'/students/import-template?format=csv')->assertOk()->streamedContent());
    }

    public function test_the_sample_excel_file_downloads_and_imports_as_is(): void
    {
        $xlsx = $this->actingAs($this->admin)->get(self::BASE.'/students/import-template')->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')->getContent();

        $file = UploadedFile::fake()->createWithContent('students.xlsx', $xlsx);
        $this->actingAs($this->admin)->post(self::BASE.'/students/import', ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('created', 3)->assertJsonPath('failed', 0);
        $this->assertTrue(EducationGroup::where('account_id', $this->school->id)->where('name', 'Class 12 - Maths')->exists());
        $this->assertSame('guardian', EducationStudent::where('admission_number', 'ADM-003')->firstOrFail()->guardians()->first()->relationship);
    }

    public function test_a_row_without_a_parent_is_refused(): void
    {
        $file = UploadedFile::fake()->createWithContent('s.csv', "student_name,student_phone,parent_phone
Solo,9876500009,
");
        $this->actingAs($this->admin)->post(self::BASE.'/students/import', ['file' => $file], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.0.line', 2);
    }

    // ------------------------------------------------------------------ announcements + reports

    public function test_an_announcement_reaches_each_parent_and_student_once(): void
    {
        $other = app(EducationStudentService::class)->create($this->school, [
            'name' => 'Diya Sharma', 'phone_number' => '919800000002', 'group_ids' => [$this->batch->id],
            'guardians' => [['name' => 'Rakesh Sharma', 'phone_number' => '919800000101', 'relationship' => 'parent']], // same parent
        ]);

        $this->actingAs($this->admin)->post(self::BASE.'/announcements', [
            'kind' => 'holiday', 'audience' => 'both', 'group_ids' => [$this->batch->id],
            'message' => 'Dear {name}, tomorrow is a holiday for Diwali. — {institute}',
        ], ['Accept' => 'application/json'])->assertStatus(202);

        $this->assertSame(['Dear Rakesh Sharma, tomorrow is a holiday for Diwali. — Bright Future Coaching'], $this->messagesTo('919800000101'), 'the shared parent gets it once');
        $this->assertCount(1, $this->messagesTo('919800000001'));
        $this->assertCount(1, $this->messagesTo('919800000002'));
        $this->assertSame(3, \App\Models\Education\EducationAnnouncement::sole()->sent_count);
    }

    public function test_the_weekly_report_goes_on_monday_with_attendance_and_tests(): void
    {
        $this->enable(['attendance_report' => ['enabled' => true, 'weekly' => true, 'monthly' => false]]);
        $attendance = app(\App\Services\Education\EducationAttendanceService::class);
        foreach (['2026-10-12' => 'present', '2026-10-13' => 'absent', '2026-10-14' => 'late', '2026-10-15' => 'present'] as $date => $status) {
            $attendance->saveSheet($this->school, $this->batch, $date, [['student_id' => $this->student->id, 'status' => $status]]);
        }
        $exam = EducationExam::create(['account_id' => $this->school->id, 'group_id' => $this->batch->id, 'name' => 'Unit Test 1', 'exam_date' => '2026-10-16', 'max_marks' => 50]);
        \App\Models\Education\EducationExamResult::create(['account_id' => $this->school->id, 'exam_id' => $exam->id, 'student_id' => $this->student->id, 'marks' => 42]);

        $alerts = app(EducationAlertService::class);
        $this->assertSame(0, $alerts->sendAttendanceReports($this->school, Carbon::parse('2026-10-18'))['sent'], 'not on a Sunday');
        $alerts->sendAttendanceReports($this->school, Carbon::parse('2026-10-19')); // Monday
        $alerts->sendAttendanceReports($this->school, Carbon::parse('2026-10-19')); // a second run

        $this->assertSame(["Dear Rakesh Sharma, Aarav Sharma's report for the week of 12 Oct: attendance 3/4 classes (75%), absent 1, late 1. Tests: Unit Test 1: 42/50. — Bright Future Coaching"], $this->messagesTo('919800000101'));
    }

    public function test_alert_pages_are_closed_to_an_account_without_education(): void
    {
        $plain = Account::factory()->create();
        $user = User::factory()->create(['account_id' => $plain->id, 'is_active' => true]);
        $user->assignRole('admin');

        $this->actingAs($user)->getJson(self::BASE.'/alerts/settings')->assertForbidden();
        $this->actingAs($user)->getJson(self::BASE.'/exams')->assertForbidden();
    }
}
