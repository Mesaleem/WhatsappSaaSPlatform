<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 2026-12-02 red-team (owner request: "for every plan, each module, create to update and delete"). For each plan a
 * real client (made the way the Super Admin makes one) runs every module's lifecycle through the API, and a second
 * client on the same plan tries every one of those ids: it must see 404, never the record. Modules outside the plan
 * are refused.
 *
 * @group redteam
 */
class PlanCrudLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        Http::fake(fn () => Http::response(['success' => true, 'data' => []], 200));
        Mail::fake();
        Queue::fake();
        Bus::fake();
        $this->super = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $this->super->assignRole('super_admin');
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u);
    }

    private function owner(string $plan): User
    {
        $id = $this->as($this->super)->postJson('/api/admin/accounts', [
            'company_name' => "Life {$plan} ".Str::random(4), 'admin_name' => 'Owner', 'admin_email' => "{$plan}-".Str::random(8).'@life.test',
            'admin_password' => 'secret-pass', 'primary_phone' => '9800000000', 'admin_phone' => '9800000001',
            'module_assignment' => 'both', 'plan_key' => $plan, 'payment_method' => 'cash',
        ])->assertCreated()->json('id');

        return User::where('account_id', $id)->orderBy('id')->firstOrFail();
    }

    private static function idOf(TestResponse $res): int
    {
        $id = $res->json('data.id') ?? $res->json('id') ?? $res->json('data.data.id');
        self::assertIsInt($id, 'no id in: '.Str::limit($res->getContent(), 300));

        return $id;
    }

    /**
     * create → list → read → update → (another client: 404 on read/update/delete) → delete → gone.
     *
     * @param array<string, mixed> $create
     * @param array<string, mixed> $update
     */
    private function lifecycle(User $a, User $b, string $base, array $create, array $update, string $updateMethod = 'PUT', bool $deletable = true): int
    {
        $id = self::idOf($this->as($a)->postJson($base, $create)->assertSuccessful());
        $this->as($a)->getJson($base)->assertOk();
        $this->as($a)->getJson("{$base}/{$id}")->assertOk();
        $this->as($a)->json($updateMethod, "{$base}/{$id}", $update)->assertSuccessful();

        foreach ([['GET', []], [$updateMethod, $update], ...($deletable ? [['DELETE', []]] : [])] as [$m, $body]) {
            $status = $this->as($b)->json($m, "{$base}/{$id}", $body)->status();
            $this->assertContains($status, [403, 404], "{$m} {$base}/{$id} by another client answered {$status}");
        }
        $this->as($a)->getJson("{$base}/{$id}")->assertOk(); // untouched by the other client

        if ($deletable) {
            $this->as($a)->deleteJson("{$base}/{$id}")->assertSuccessful();
            $this->assertContains($this->as($a)->getJson("{$base}/{$id}")->status(), [404, 410]);
        }

        return $id;
    }

    public function test_ads_and_crm_plan_every_crm_record_lifecycle(): void
    {
        $a = $this->owner('meta_ads_crm');
        $b = $this->owner('meta_ads_crm');

        $this->lifecycle($a, $b, '/api/crm/leads', ['phone_number' => '919811100001', 'name' => 'Lead'], ['phone_number' => '919811100001', 'name' => 'Lead renamed']);
        $this->lifecycle($a, $b, '/api/crm/contacts', ['phone_number' => '919811100002', 'name' => 'Contact'], ['phone_number' => '919811100002', 'name' => 'Contact renamed']);
        $this->lifecycle($a, $b, '/api/crm/companies', ['name' => 'Acme'], ['name' => 'Acme Pvt Ltd']);
        $this->lifecycle($a, $b, '/api/crm/deals', ['name' => 'Big order', 'value' => '25000'], ['name' => 'Bigger order', 'value' => '30000']);

        // Out of plan: no school module.
        $this->as($a)->getJson('/api/industry/education/students')->assertForbidden();
    }

    public function test_education_plan_school_records_lifecycle(): void
    {
        $a = $this->owner('education');
        $b = $this->owner('education');
        $edu = '/api/industry/education';

        $student = ['phone_number' => '919822200001', 'name' => 'Asha', 'guardians' => [['phone_number' => '919822200002', 'name' => 'Parent', 'relationship' => 'parent']]];
        $this->lifecycle($a, $b, "{$edu}/students", $student, [...$student, 'name' => 'Asha K'], 'PATCH', false);
        $batch = $this->lifecycle($a, $b, "{$edu}/groups", ['name' => 'Class 5A', 'academic_year' => '2026-27'], ['name' => 'Class 5B', 'academic_year' => '2026-27'], 'PATCH', false);
        $this->lifecycle($a, $b, "{$edu}/fee-items", ['name' => 'Tuition', 'amount' => '1500.00'], ['name' => 'Tuition fee', 'amount' => '1600.00'], 'PATCH', false);

        // Tests: create, edit, delete; another school sees none of it.
        $exam = self::idOf($this->as($a)->postJson("{$edu}/exams", ['group_id' => $batch, 'name' => 'Unit 1', 'subject' => 'Maths', 'exam_date' => '2026-10-15', 'max_marks' => 50])->assertSuccessful());
        $this->as($a)->patchJson("{$edu}/exams/{$exam}", ['group_id' => $batch, 'name' => 'Unit 1 (rev)', 'subject' => 'Maths', 'exam_date' => '2026-10-16', 'max_marks' => 50])->assertSuccessful();
        $this->assertContains($this->as($b)->patchJson("{$edu}/exams/{$exam}", ['name' => 'x'])->status(), [403, 404, 422]);
        $this->assertContains($this->as($b)->deleteJson("{$edu}/exams/{$exam}")->status(), [403, 404]);
        $this->as($a)->deleteJson("{$edu}/exams/{$exam}")->assertSuccessful();

        // B cannot hang a test on A's class.
        $this->assertContains($this->as($b)->postJson("{$edu}/exams", ['group_id' => $batch, 'name' => 'X', 'exam_date' => '2026-10-15', 'max_marks' => 10])->status(), [403, 404, 422]);

        // Out of plan: no CRM, no Meta Ads.
        $this->as($a)->getJson('/api/crm/leads')->assertForbidden();
        $this->as($a)->getJson('/api/social/ads/dashboard')->assertForbidden();
    }

    public function test_starter_plan_contact_group_lifecycle_and_nothing_else(): void
    {
        $a = $this->owner('starter');
        $b = $this->owner('starter');

        $group = self::idOf($this->as($a)->postJson('/api/groups/create', ['name' => 'Customers', 'contacts' => [['phone_number' => '919833300001']]])->assertSuccessful());
        $this->as($a)->getJson('/api/groups')->assertOk();
        $this->assertContains($this->as($b)->deleteJson("/api/groups/{$group}")->status(), [403, 404]);
        $this->assertContains($this->as($b)->getJson("/api/groups/{$group}/contacts/export")->status(), [403, 404]);
        $this->as($a)->deleteJson("/api/groups/{$group}")->assertSuccessful();

        $this->as($a)->getJson('/api/crm/leads')->assertForbidden();
        $this->as($a)->getJson('/api/industry/education/students')->assertForbidden();
        $this->as($a)->getJson('/api/social/ads/dashboard')->assertForbidden();
    }
}
