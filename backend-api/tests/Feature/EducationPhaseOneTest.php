<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AccountIndustry;
use App\Models\Capability;
use App\Models\Collections\CollectionChargeAssignment;
use App\Models\Education\EducationGroup;
use App\Models\Education\EducationStudent;
use App\Models\Invoice;
use App\Models\User;
use App\Models\WhatsAppSession;
use App\Services\Billing\InvoiceCreditService;
use App\Services\Education\EducationAlertService;
use App\Services\Education\EducationFeeService;
use App\Services\Education\EducationGroupService;
use App\Services\Education\EducationRecurringFeeService;
use App\Services\Education\EducationStudentService;
use App\Support\PlanCatalog;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Education phase 1 (2026-12-02): institute settings, repeating fees, the parents' fee page with UPI and
 * PDF receipts, links in fee messages, and the test reminder — through the real API and send path.
 */
class EducationPhaseOneTest extends TestCase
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

    /** @return list<string> */
    private function messagesTo(string $phone): array
    {
        return collect($this->sent)->filter(fn ($d) => str_starts_with((string) ($d['to'] ?? ''), $phone))->pluck('message')->values()->all();
    }

    private function fee(string $due, string $amount = '2500', string $frequency = 'monthly', string $name = 'Tuition Fee'): CollectionChargeAssignment
    {
        $fees = app(EducationFeeService::class);
        $item = $fees->createItem($this->school, ['name' => $name, 'amount' => $amount, 'frequency' => $frequency]);

        return $fees->assign($this->school, $this->student, ['charge_item_id' => $item->id, 'due_date' => $due]);
    }

    private function feeDates(): array
    {
        return CollectionChargeAssignment::query()->where('account_id', $this->school->id)->orderBy('due_date')
            ->pluck('due_date')->map(fn ($d) => $d->toDateString())->all();
    }

    // ------------------------------------------------------------------ settings

    public function test_the_institute_type_and_upi_details_are_saved_and_checked(): void
    {
        $this->actingAs($this->admin)->getJson(self::BASE.'/settings')->assertOk()
            ->assertJsonPath('data.institution_type', 'tuition')->assertJsonPath('data.upi_id', null);

        $this->actingAs($this->admin)->putJson(self::BASE.'/settings', ['institution_type' => 'school', 'upi_id' => 'brightfuture@okhdfc', 'upi_name' => 'Bright Future', 'receipt_note' => 'Fees once paid are not refundable.'])
            ->assertOk()->assertJsonPath('data.institution_type', 'school')->assertJsonPath('data.upi_id', 'brightfuture@okhdfc');

        $this->actingAs($this->admin)->putJson(self::BASE.'/settings', ['institution_type' => 'school', 'upi_id' => 'not a upi'])
            ->assertStatus(422)->assertJsonValidationErrors('upi_id');
        $this->actingAs($this->admin)->putJson(self::BASE.'/settings', ['institution_type' => 'hospital'])
            ->assertStatus(422)->assertJsonValidationErrors('institution_type');
    }

    // ------------------------------------------------------------------ repeating fees

    public function test_a_monthly_fee_creates_the_next_one_a_week_before_it_is_due_and_only_once(): void
    {
        $this->fee('2026-12-05', '1500');
        $recurring = app(EducationRecurringFeeService::class);

        $this->assertSame(0, $recurring->run($this->school, Carbon::parse('2026-12-20')), 'too early: next one is due 5 Jan');
        $this->assertSame(1, $recurring->run($this->school, Carbon::parse('2026-12-29')));
        $this->assertSame(0, $recurring->run($this->school, Carbon::parse('2026-12-29')), 'a second run the same day');
        $this->assertSame(['2026-12-05', '2027-01-05'], $this->feeDates());
        $this->assertEquals(1500.0, (float) CollectionChargeAssignment::query()->latest('id')->value('amount_due'), 'same amount as the latest one');

        // Through the daily command too.
        Carbon::setTestNow('2027-01-29');
        $this->artisan('education:recurring-fees')->assertSuccessful();
        Carbon::setTestNow();
        $this->assertSame(['2026-12-05', '2027-01-05', '2027-02-05'], $this->feeDates());
    }

    public function test_repeating_stops_for_a_one_time_fee_a_cancelled_latest_fee_or_a_student_who_left(): void
    {
        $this->fee('2026-12-05', '900', 'one_time', 'Admission Fee');
        $quarterly = $this->fee('2026-12-05', '3000', 'quarterly', 'Lab Fee');
        $recurring = app(EducationRecurringFeeService::class);

        $this->assertSame(1, $recurring->run($this->school, Carbon::parse('2027-02-27')), 'only the quarterly fee repeats (due 5 Mar)');

        // Cancelling the latest one stops it for this student.
        $latest = CollectionChargeAssignment::query()->where('charge_item_id', $quarterly->charge_item_id)->latest('due_date')->first();
        app(EducationFeeService::class)->cancelFee($this->school, $this->student, $latest->id, 'Left the lab course');
        $this->assertSame(0, $recurring->run($this->school, Carbon::parse('2027-05-30')));

        $monthly = $this->fee('2027-05-01', '1500');
        $this->student->forceFill(['status' => 'withdrawn'])->save();
        $this->assertSame(0, $recurring->run($this->school, Carbon::parse('2027-05-30')), 'a withdrawn student gets no new fees');
        $this->assertNotNull($monthly->id);
    }

    // ------------------------------------------------------------------ fee page, UPI, receipts

    public function test_a_fee_reminder_links_to_the_parents_fee_page_with_upi(): void
    {
        $this->actingAs($this->admin)->putJson(self::BASE.'/settings', ['institution_type' => 'tuition', 'upi_id' => 'brightfuture@okhdfc', 'upi_name' => 'Bright Future'])->assertOk();
        $this->actingAs($this->admin)->putJson(self::BASE.'/alerts/settings', ['fee_reminder' => ['enabled' => true, 'days_before' => 3]])->assertOk();
        $fee = $this->fee(Carbon::today()->addDays(3)->toDateString());

        $this->artisan('education:fee-reminders')->assertSuccessful();

        $message = $this->messagesTo('919800000101')[0];
        $this->assertMatchesRegularExpression('#/fee/([A-Za-z0-9]{40})#', $message);
        preg_match('#/fee/([A-Za-z0-9]{40})#', $message, $m);
        $this->assertSame($m[1], $fee->fresh()->public_token);

        $page = $this->getJson('/api/public/fees/'.$m[1])->assertOk();
        $page->assertJsonPath('data.student_name', 'Aarav Sharma')->assertJsonPath('data.fee_name', 'Tuition Fee')
            ->assertJsonPath('data.outstanding', '2500.00')->assertJsonPath('data.upi.id', 'brightfuture@okhdfc');
        $this->assertStringStartsWith('upi://pay?pa=brightfuture%40okhdfc&pn=Bright%20Future&am=2500.00&cu=INR', $page->json('data.upi.link'));
        $this->assertArrayNotHasKey('institute_email', $page->json('data'));

        // The link is never in the app's own fee API.
        $this->actingAs($this->admin)->getJson(self::BASE."/students/{$this->student->id}/fees")->assertOk()->assertDontSee($m[1]);
        $this->getJson('/api/public/fees/'.str_repeat('a', 40))->assertNotFound();
        $this->getJson('/api/public/fees/short')->assertNotFound();
    }

    public function test_a_payment_sends_a_receipt_link_that_opens_a_pdf(): void
    {
        $this->actingAs($this->admin)->putJson(self::BASE.'/alerts/settings', ['fee_paid' => ['enabled' => true]])->assertOk();
        $fee = $this->fee(Carbon::today()->addDays(10)->toDateString());

        $this->actingAs($this->admin)->postJson(self::BASE."/students/{$this->student->id}/fees/{$fee->id}/payments", ['amount' => '1000', 'payment_date' => '2026-12-01', 'payment_method' => 'upi', 'reference' => 'UPI123'])->assertCreated();

        $message = $this->messagesTo('919800000101')[0];
        $this->assertMatchesRegularExpression('#/api/public/fees/[A-Za-z0-9]{40}/receipts/\d+#', $message);
        preg_match('#(/api/public/fees/[A-Za-z0-9]{40}/receipts/(\d+))#', $message, $m);

        $pdf = $this->get($m[1])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $token = $fee->fresh()->public_token;
        $this->getJson("/api/public/fees/{$token}")->assertOk()->assertJsonPath('data.outstanding', '1500.00')
            ->assertJsonPath('data.payments.0.amount', '1000.00')->assertJsonPath('data.upi', null);

        // Another fee's payment is not reachable through this link.
        $other = $this->fee(Carbon::today()->addDays(20)->toDateString(), '500', 'one_time', 'Books');
        $otherPayment = app(EducationFeeService::class)->recordPayment($this->school, $this->student, $other->id, ['amount' => '500']);
        $otherPaymentId = $otherPayment['payment']['id'] ?? \App\Models\Collections\CollectionPayment::query()->latest('id')->value('id');
        $this->get("/api/public/fees/{$token}/receipts/{$otherPaymentId}")->assertNotFound();
    }

    // ------------------------------------------------------------------ test reminder

    public function test_parents_get_a_reminder_before_a_test_once(): void
    {
        $examDate = Carbon::today()->addDay()->toDateString();
        $this->actingAs($this->admin)->postJson(self::BASE.'/exams', ['group_id' => $this->batch->id, 'name' => 'Unit Test 2', 'subject' => 'Science', 'exam_date' => $examDate, 'max_marks' => 50])->assertCreated();

        $this->artisan('education:exam-reminders')->assertSuccessful();
        $this->assertSame([], $this->messagesTo('919800000101'), 'off until switched on');

        $this->actingAs($this->admin)->putJson(self::BASE.'/alerts/settings', ['exam_reminder' => ['enabled' => true, 'days_before' => 1]])->assertOk();
        $this->artisan('education:exam-reminders')->assertSuccessful();
        $this->artisan('education:exam-reminders')->assertSuccessful();

        $messages = $this->messagesTo('919800000101');
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Aarav Sharma has a test: Unit Test 2 Science on '.Carbon::parse($examDate)->format('d M Y').' (max marks 50)', $messages[0]);

        $this->actingAs($this->admin)->putJson(self::BASE.'/alerts/settings', ['exam_reminder' => ['days_before' => 9]])
            ->assertStatus(422);
        $this->assertSame(0, app(EducationAlertService::class)->sendExamReminders($this->school, Carbon::today()->addDays(5))['sent']);
    }
}
