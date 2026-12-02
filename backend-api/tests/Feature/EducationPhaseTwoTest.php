<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AccountIndustry;
use App\Models\Capability;
use App\Models\Education\EducationAnnouncement;
use App\Models\Education\EducationGroup;
use App\Models\Education\EducationStudent;
use App\Models\Education\EducationTimetableSlot;
use App\Models\Invoice;
use App\Models\User;
use App\Models\WhatsAppSession;
use App\Services\Billing\InvoiceCreditService;
use App\Services\Education\EducationGroupService;
use App\Services\Education\EducationStudentService;
use App\Support\PlanCatalog;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Education phase 2 (2026-12-02): homework, the weekly timetable and year-end promotion, through the real API. */
class EducationPhaseTwoTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/industry/education';

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    private Account $school;

    private User $admin;

    private EducationGroup $class9;

    private EducationGroup $class10;

    private EducationStudent $aarav;

    private EducationStudent $riya;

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
        $this->admin = $this->adminOf($this->school);
        $groups = app(EducationGroupService::class);
        $this->class9 = $groups->create($this->school, ['name' => 'Class 9']);
        $this->class10 = $groups->create($this->school, ['name' => 'Class 10']);
        $students = app(EducationStudentService::class);
        $this->aarav = $students->create($this->school, [
            'name' => 'Aarav Sharma', 'phone_number' => '919800000001', 'group_ids' => [$this->class9->id],
            'guardians' => [['name' => 'Rakesh Sharma', 'phone_number' => '919800000101', 'relationship' => 'parent']],
        ]);
        $this->riya = $students->create($this->school, [
            'name' => 'Riya Patel', 'phone_number' => '919800000002', 'group_ids' => [$this->class9->id],
            'guardians' => [['name' => 'Meena Patel', 'phone_number' => '919800000102', 'relationship' => 'parent']],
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

    private function adminOf(Account $account): User
    {
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('admin');

        return $user;
    }

    /** @return list<string> */
    private function messagesTo(string $phone): array
    {
        return collect($this->sent)->filter(fn ($d) => str_starts_with((string) ($d['to'] ?? ''), $phone))->pluck('message')->values()->all();
    }

    // ------------------------------------------------------------------ homework

    public function test_homework_goes_to_the_class_parents_with_subject_and_due_date(): void
    {
        $other = app(EducationStudentService::class)->create($this->school, [
            'name' => 'Kabir', 'phone_number' => '919800000003', 'group_ids' => [$this->class10->id],
            'guardians' => [['name' => 'Kabir Papa', 'phone_number' => '919800000103', 'relationship' => 'parent']],
        ]);

        $this->actingAs($this->admin)->post(self::BASE.'/announcements', [
            'kind' => 'homework', 'audience' => 'parents', 'group_ids' => [$this->class9->id],
            'subject' => 'Maths', 'due_date' => '2026-12-05', 'message' => 'Dear {name}, exercise 4.2 questions 1–10.',
        ], ['Accept' => 'application/json'])->assertStatus(202);

        $msg = $this->messagesTo('919800000101');
        $this->assertCount(1, $msg);
        $this->assertSame("📚 Homework — Maths\nDue: Sat, 5 Dec\n\nDear Rakesh Sharma, exercise 4.2 questions 1–10.", $msg[0]);
        $this->assertCount(1, $this->messagesTo('919800000102'));
        $this->assertSame([], $this->messagesTo('919800000103'), 'another class gets nothing');
        $this->assertSame([], $this->messagesTo('919800000001'), 'parents only');
        $this->assertNotNull($other->id);

        $this->actingAs($this->admin)->getJson(self::BASE.'/announcements?kind=homework')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.subject', 'Maths')->assertJsonPath('data.0.due_date', '2026-12-05')
            ->assertJsonPath('data.0.sent_count', 2);
        $this->actingAs($this->admin)->getJson(self::BASE.'/announcements?kind=holiday')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_homework_needs_a_subject_and_a_class_and_a_timetable_cannot_be_posted_as_a_notice(): void
    {
        $post = fn (array $d) => $this->actingAs($this->admin)->post(self::BASE.'/announcements', $d + ['audience' => 'parents', 'message' => 'Do chapter 3'], ['Accept' => 'application/json']);

        $post(['kind' => 'homework', 'group_ids' => [$this->class9->id]])->assertStatus(422)->assertJsonValidationErrors('subject');
        $post(['kind' => 'homework', 'subject' => 'Science'])->assertStatus(422);
        $post(['kind' => 'timetable'])->assertStatus(422)->assertJsonValidationErrors('kind');
        $this->assertSame(0, EducationAnnouncement::count());
        $this->assertSame([], $this->sent);

        // An ordinary notice has no homework fields.
        $post(['kind' => 'general', 'subject' => 'ignored', 'due_date' => '2026-12-05'])->assertStatus(202);
        $this->assertNull(EducationAnnouncement::sole()->subject);
        $this->assertStringStartsWith('Do chapter 3', $this->messagesTo('919800000101')[0]);
    }

    // ------------------------------------------------------------------ timetable

    private function week(): array
    {
        return ['slots' => [
            ['day_of_week' => 1, 'start_time' => '10:00', 'end_time' => '11:00', 'subject' => 'Science', 'teacher' => 'Mrs. Iyer'],
            ['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '10:00', 'subject' => 'Maths', 'teacher' => 'Mr. Rao', 'room' => '12'],
            ['day_of_week' => 3, 'start_time' => '16:00', 'end_time' => '17:30', 'subject' => 'English', 'teacher' => ''],
        ]];
    }

    public function test_a_timetable_is_saved_as_a_week_and_sent_to_the_class(): void
    {
        $this->actingAs($this->admin)->putJson(self::BASE."/groups/{$this->class9->id}/timetable", $this->week())->assertOk()
            ->assertJsonCount(3, 'data.slots')->assertJsonPath('data.slots.0.subject', 'Maths')->assertJsonPath('data.slots.2.teacher', null);

        // Saving again replaces the week.
        $this->actingAs($this->admin)->putJson(self::BASE."/groups/{$this->class9->id}/timetable", ['slots' => array_slice($this->week()['slots'], 0, 2)])->assertOk();
        $this->actingAs($this->admin)->getJson(self::BASE."/groups/{$this->class9->id}/timetable")->assertOk()->assertJsonCount(2, 'data.slots');
        $this->actingAs($this->admin)->putJson(self::BASE."/groups/{$this->class9->id}/timetable", $this->week())->assertOk();

        $this->actingAs($this->admin)->postJson(self::BASE."/groups/{$this->class9->id}/timetable/send", ['audience' => 'both'])->assertStatus(202);
        $expected = "Dear Rakesh Sharma, here is the timetable for Class 9:\n\nMon\n09:00–10:00 Maths (Mr. Rao, Room 12)\n10:00–11:00 Science (Mrs. Iyer)\n\nWed\n16:00–17:30 English\n\n— Bright Future Coaching";
        $this->assertSame([$expected], $this->messagesTo('919800000101'));
        $this->assertCount(1, $this->messagesTo('919800000001'), 'students too ("both")');
        $this->assertSame('timetable', EducationAnnouncement::sole()->kind);
    }

    public function test_the_timetable_refuses_overlaps_bad_times_other_institutes_and_an_empty_send(): void
    {
        $this->actingAs($this->admin)->postJson(self::BASE."/groups/{$this->class9->id}/timetable/send", ['audience' => 'parents'])->assertStatus(422);

        $put = fn (array $slots) => $this->actingAs($this->admin)->putJson(self::BASE."/groups/{$this->class9->id}/timetable", ['slots' => $slots]);
        $put([['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '10:00', 'subject' => 'A'], ['day_of_week' => 1, 'start_time' => '09:30', 'end_time' => '10:30', 'subject' => 'B']])
            ->assertStatus(422)->assertJsonValidationErrors('slots.1.start_time');
        $put([['day_of_week' => 2, 'start_time' => '11:00', 'end_time' => '10:00', 'subject' => 'A']])->assertStatus(422)->assertJsonValidationErrors('slots.0.end_time');
        $put([['day_of_week' => 8, 'start_time' => '9am', 'end_time' => '10:00', 'subject' => 'A']])->assertStatus(422)->assertJsonValidationErrors(['slots.0.day_of_week', 'slots.0.start_time']);
        // Back-to-back periods are fine; an empty week clears it.
        $put([['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '10:00', 'subject' => 'A'], ['day_of_week' => 1, 'start_time' => '10:00', 'end_time' => '11:00', 'subject' => 'B']])->assertOk();
        $put([])->assertOk()->assertJsonCount(0, 'data.slots');

        $otherAdmin = $this->adminOf($this->school());
        $this->actingAs($otherAdmin)->getJson(self::BASE."/groups/{$this->class9->id}/timetable")->assertNotFound();
        $this->actingAs($otherAdmin)->putJson(self::BASE."/groups/{$this->class9->id}/timetable", $this->week())->assertNotFound();
        $this->assertSame(0, EducationTimetableSlot::count());
    }

    // ------------------------------------------------------------------ promotion

    public function test_a_class_is_promoted_except_the_students_held_back(): void
    {
        $res = $this->actingAs($this->admin)->postJson(self::BASE."/groups/{$this->class9->id}/promote", ['to_group_id' => $this->class10->id, 'student_ids' => [$this->aarav->id], 'archive' => false])
            ->assertOk()->assertJsonPath('data.moved', 1)->assertJsonPath('data.group.students_count', 1);
        $this->assertStringContainsString('moved to Class 10', $res->json('message'));

        $this->assertSame(['Class 10'], $this->aarav->fresh()->groups->pluck('name')->all());
        $this->assertSame(['Class 9'], $this->riya->fresh()->groups->pluck('name')->all(), 'held back');

        // The rest, and the old class archived.
        $this->actingAs($this->admin)->postJson(self::BASE."/groups/{$this->class9->id}/promote", ['to_group_id' => $this->class10->id, 'archive' => true])->assertOk()->assertJsonPath('data.moved', 1);
        $this->assertSame('archived', $this->class9->fresh()->status);
        $this->assertSame(2, $this->class10->students()->count());
    }

    public function test_passed_out_students_are_marked_graduated_and_bad_targets_are_refused(): void
    {
        $this->actingAs($this->admin)->postJson(self::BASE."/groups/{$this->class9->id}/promote", ['to_group_id' => $this->class9->id])->assertStatus(422)->assertJsonValidationErrors('to_group_id');
        $foreign = app(EducationGroupService::class)->create($this->school(), ['name' => 'Elsewhere']);
        $this->actingAs($this->admin)->postJson(self::BASE."/groups/{$this->class9->id}/promote", ['to_group_id' => $foreign->id])->assertStatus(422);
        $this->actingAs($this->admin)->postJson(self::BASE."/groups/{$this->class9->id}/promote", ['to_group_id' => $this->class10->id, 'student_ids' => [999999]])
            ->assertStatus(422)->assertJsonValidationErrors('student_ids');
        $this->assertSame(2, $this->class9->students()->count(), 'nothing moved');

        $this->actingAs($this->admin)->postJson(self::BASE."/groups/{$this->class9->id}/promote", ['to_group_id' => null])->assertOk()
            ->assertJsonPath('data.graduated', 2)->assertJsonPath('message', '2 student(s) marked as passed out.');
        $this->assertSame('graduated', $this->aarav->fresh()->status);
        $this->assertSame(0, $this->class9->students()->count());

        $this->actingAs($this->adminOf($this->school()))->postJson(self::BASE."/groups/{$this->class10->id}/promote", ['to_group_id' => null])->assertNotFound();
    }

    public function test_the_migration_rolls_back_and_forward(): void
    {
        $migration = require database_path('migrations/2026_12_02_160000_education_phase_two.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('education_timetable_slots'));
        $this->assertFalse(Schema::hasColumn('education_announcements', 'due_date'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('education_timetable_slots'));
        $this->assertTrue(Schema::hasColumn('education_announcements', 'subject'));
    }
}
