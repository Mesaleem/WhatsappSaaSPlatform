<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AccountIndustry;
use App\Models\Capability;
use App\Models\CrmLead;
use App\Models\Education\EducationGroup;
use App\Models\Education\EducationStudent;
use App\Models\Invoice;
use App\Models\User;
use App\Models\WhatsAppSession;
use App\Services\Billing\InvoiceCreditService;
use App\Services\Education\EducationGroupService;
use App\Support\PlanCatalog;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Admission enquiries (2026-12-02): public form → lead → Admit → student, through the real API. */
class EducationEnquiryTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/industry/education';

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    private Account $school;

    private User $admin;

    private EducationGroup $batch;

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
        $this->batch = app(EducationGroupService::class)->create($this->school, ['name' => 'Class 9 Maths']);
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

    private function formToken(): string
    {
        $url = $this->actingAs($this->admin)->getJson(self::BASE.'/settings')->assertOk()->json('data.enquiry_url');
        $this->assertMatchesRegularExpression('#/enquiry/[A-Za-z0-9]{40}$#', $url);

        return substr($url, -40);
    }

    private function enquiry(array $overrides = []): array
    {
        return $overrides + ['student_name' => 'Riya Patel', 'parent_name' => 'Meena Patel', 'phone_number' => '9811122233', 'group_id' => $this->batch->id, 'message' => 'Evening batch please'];
    }

    public function test_a_parent_sends_the_public_form_and_it_becomes_an_enquiry_with_a_thank_you(): void
    {
        $token = $this->formToken();
        $this->assertSame($token, $this->formToken(), 'the link does not change');

        $this->getJson("/api/public/enquiry/{$token}")->assertOk()
            ->assertJsonPath('data.institute', 'Bright Future Coaching')->assertJsonPath('data.groups.0.name', 'Class 9 Maths');

        $this->postJson("/api/public/enquiry/{$token}", $this->enquiry())->assertCreated();

        $lead = CrmLead::sole();
        $this->assertSame(CrmLead::SOURCE_WEBSITE, $lead->source);
        $this->assertSame('education_enquiry', $lead->attribution['channel']);
        $this->assertSame('Meena Patel', $lead->contact->name);

        $thanks = $this->messagesTo('919811122233');
        $this->assertCount(1, $thanks);
        $this->assertStringContainsString('thank you for your admission enquiry for Riya Patel at Bright Future Coaching', $thanks[0]);

        $this->actingAs($this->admin)->getJson(self::BASE.'/enquiries')->assertOk()
            ->assertJsonPath('data.0.student_name', 'Riya Patel')->assertJsonPath('data.0.group_name', 'Class 9 Maths')
            ->assertJsonPath('data.0.message', 'Evening batch please')->assertJsonPath('data.0.status', 'new');
    }

    public function test_the_public_form_refuses_bots_bad_input_and_unknown_links(): void
    {
        $token = $this->formToken();

        $this->postJson("/api/public/enquiry/{$token}", $this->enquiry(['website' => 'http://spam']))->assertStatus(422);
        $this->postJson("/api/public/enquiry/{$token}", $this->enquiry(['phone_number' => 'call me']))->assertStatus(422)->assertJsonValidationErrors('phone_number');
        $other = app(EducationGroupService::class)->create($this->school(), ['name' => 'Elsewhere']);
        $this->postJson("/api/public/enquiry/{$token}", $this->enquiry(['group_id' => $other->id]))->assertStatus(422)->assertJsonValidationErrors('group_id');
        $this->getJson('/api/public/enquiry/'.str_repeat('x', 40))->assertNotFound();
        $this->assertSame(0, CrmLead::count());

        // The thank-you can be switched off.
        $this->actingAs($this->admin)->putJson(self::BASE.'/settings', ['institution_type' => 'tuition', 'enquiry_auto_reply' => false])->assertOk()
            ->assertJsonPath('data.enquiry_auto_reply', false);
        $this->postJson("/api/public/enquiry/{$token}", $this->enquiry())->assertCreated();
        $this->assertSame([], $this->messagesTo('919811122233'));

        // A suspended institute's form is gone.
        $this->school->forceFill(['status' => 'suspended'])->save();
        $this->getJson("/api/public/enquiry/{$token}")->assertNotFound();
    }

    public function test_staff_add_a_walk_in_enquiry_and_admit_it_as_a_student(): void
    {
        $id = $this->actingAs($this->admin)->postJson(self::BASE.'/enquiries', $this->enquiry(['group_id' => null]))->assertCreated()->json('data.id');
        $this->assertSame(CrmLead::SOURCE_MANUAL, CrmLead::find($id)->source);
        $this->assertSame([], $this->messagesTo('919811122233'), 'no thank-you for an enquiry typed in by staff');

        // The student needs a number of their own (or the other parent's).
        $this->actingAs($this->admin)->postJson(self::BASE."/enquiries/{$id}/admit", ['student_phone' => '9811122233', 'group_ids' => [$this->batch->id]])
            ->assertStatus(422)->assertJsonValidationErrors('student_phone');

        $studentId = $this->actingAs($this->admin)->postJson(self::BASE."/enquiries/{$id}/admit", ['student_phone' => '9811122244', 'admission_number' => 'BF-101', 'group_ids' => [$this->batch->id]])
            ->assertCreated()->assertJsonPath('data.enquiry.status', 'converted')->json('data.student_id');

        $student = EducationStudent::with(['contact', 'guardians.contact', 'groups'])->find($studentId);
        $this->assertSame('Riya Patel', $student->contact->name);
        $this->assertSame('BF-101', $student->admission_number);
        $this->assertSame('Meena Patel', $student->guardians->first()->contact->name);
        $this->assertSame(['Class 9 Maths'], $student->groups->pluck('name')->all());
        $this->assertSame($studentId, CrmLead::find($id)->attribution['student_id']);

        $this->actingAs($this->admin)->postJson(self::BASE."/enquiries/{$id}/admit", ['student_phone' => '9811122255'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson(self::BASE."/enquiries/{$id}/status", ['status' => 'new'])->assertStatus(422);
    }

    public function test_an_enquiry_can_be_followed_up_or_closed_and_stays_inside_its_institute(): void
    {
        $id = $this->actingAs($this->admin)->postJson(self::BASE.'/enquiries', $this->enquiry())->assertCreated()->json('data.id');

        $this->actingAs($this->admin)->postJson(self::BASE."/enquiries/{$id}/status", ['status' => 'contacted'])->assertOk()->assertJsonPath('data.status', 'contacted');
        $this->actingAs($this->admin)->postJson(self::BASE."/enquiries/{$id}/status", ['status' => 'not_converted', 'reason' => 'Joined another class'])
            ->assertOk()->assertJsonPath('data.not_converted_reason', 'Joined another class');
        $this->actingAs($this->admin)->postJson(self::BASE."/enquiries/{$id}/status", ['status' => 'converted'])->assertStatus(422);
        $this->actingAs($this->admin)->getJson(self::BASE.'/enquiries?status=not_converted')->assertOk()->assertJsonCount(1, 'data');

        // Another institute cannot see or touch it; an ordinary CRM lead is not an enquiry.
        $otherAdmin = $this->adminOf($this->school());
        $this->actingAs($otherAdmin)->getJson(self::BASE.'/enquiries')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($otherAdmin)->postJson(self::BASE."/enquiries/{$id}/status", ['status' => 'contacted'])->assertNotFound();
        $this->actingAs($otherAdmin)->postJson(self::BASE."/enquiries/{$id}/admit", ['student_phone' => '9811122299'])->assertNotFound();

        $plain = app(\App\Services\Crm\CrmLeadService::class)->create($this->school, ['phone_number' => '9811100000', 'name' => 'Not an enquiry']);
        $this->actingAs($this->admin)->postJson(self::BASE."/enquiries/{$plain->id}/status", ['status' => 'contacted'])->assertNotFound();
    }
}
