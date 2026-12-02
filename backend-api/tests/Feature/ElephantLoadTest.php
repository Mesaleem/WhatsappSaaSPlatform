<?php

namespace Tests\Feature;

use App\Models\MessageDispatchLog;
use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 2026-12-02 "elephant" load test (owner request: "test the elephant test for each and every module"). Each module
 * is filled with a large client's worth of data, then:
 *  - every list endpoint must cost the same number of queries for 10 rows as for 100 (no query per row: N+1), and
 *    answer within a time budget;
 *  - exports stream every row within a budget; imports take a full file (the per-file maximum) within a budget.
 * Budgets are for the in-memory test database and are generous; a regression (a query per row, an export that
 * loads everything) blows through them by orders of magnitude.
 *
 * @group elephant
 */
class ElephantLoadTest extends TestCase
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
            'company_name' => "Elephant {$plan}", 'admin_name' => 'Owner', 'admin_email' => "{$plan}-".Str::random(8).'@load.test',
            'admin_password' => 'secret-pass', 'primary_phone' => '9800000000', 'admin_phone' => '9800000001',
            'module_assignment' => 'both', 'plan_key' => $plan, 'payment_method' => 'cash',
        ])->assertCreated()->json('id');

        return User::where('account_id', $id)->orderBy('id')->firstOrFail();
    }

    /** @return array{0: TestResponse, 1: int, 2: float} response, queries, seconds */
    private function measure(callable $call): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $t = microtime(true);
        $res = $call();
        $secs = microtime(true) - $t;
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$res, $queries, $secs];
    }

    /** A list must answer in budget and cost the same for 10 rows as for 100. */
    private function assertFlatList(User $u, string $url, float $budget = 3.0): void
    {
        $sep = str_contains($url, '?') ? '&' : '?';
        [$small, $q10] = $this->measure(fn () => $this->as($u)->getJson("{$url}{$sep}per_page=10"));
        $small->assertOk();
        [$big, $q100, $secs] = $this->measure(fn () => $this->as($u)->getJson("{$url}{$sep}per_page=100"));
        $big->assertOk();
        $this->assertLessThanOrEqual($q10 + 2, $q100, "{$url}: {$q10} queries for 10 rows but {$q100} for 100 (a query per row)");
        $this->assertLessThan($budget, $secs, "{$url} took {$secs}s");
    }

    /** An export streams every row within budget. Returns the number of data lines. */
    private function exportLines(User $u, string $url, float $budget = 30.0): int
    {
        $t = microtime(true);
        $res = $this->as($u)->get($url);
        $res->assertOk();
        $body = method_exists($res->baseResponse, 'getFile') ? file_get_contents($res->baseResponse->getFile()->getPathname()) : $res->streamedContent();
        $secs = microtime(true) - $t;
        $this->assertLessThan($budget, $secs, "{$url} took {$secs}s");

        return max(0, substr_count(rtrim((string) $body, "\r\n"), "\n"));
    }

    private function csv(array $header, iterable $rows, string $name): UploadedFile
    {
        $out = implode(',', $header)."\n";
        foreach ($rows as $r) {
            $out .= implode(',', $r)."\n";
        }

        return UploadedFile::fake()->createWithContent($name, $out);
    }

    /** Insert rows in chunks (fast seeding without the API). */
    private function bulkInsert(string $table, \Closure $row, int $n): void
    {
        $buffer = [];
        for ($i = 1; $i <= $n; $i++) {
            $buffer[] = $row($i);
            if (count($buffer) === 500) {
                DB::table($table)->insert($buffer);
                $buffer = [];
            }
        }
        if ($buffer !== []) {
            DB::table($table)->insert($buffer);
        }
    }

    /** ELEPHANT_TRACE=1 prints each step's time (to find a slow step). */
    private function trace(string $step): void
    {
        static $t = null;
        if (getenv('ELEPHANT_TRACE')) {
            fwrite(STDERR, sprintf("[%6.1fs] %s
", $t === null ? 0 : microtime(true) - $t, $step));
        }
        $t = microtime(true);
    }

    public function test_crm_with_twenty_thousand_leads(): void
    {
        $owner = $this->owner('meta_ads_crm');
        $acc = $owner->account_id;
        $now = now()->toDateTimeString();
        $n = (int) (getenv('ELEPHANT_CRM_N') ?: 20000);
        $this->trace('start');
        $this->bulkInsert('contacts', fn ($i) => ['account_id' => $acc, 'phone_number' => '9170'.str_pad((string) $i, 8, '0', STR_PAD_LEFT), 'name' => "Contact {$i}", 'created_at' => $now, 'updated_at' => $now], $n);
        $first = (int) DB::table('contacts')->where('account_id', $acc)->min('id');
        $this->bulkInsert('crm_leads', fn ($i) => ['account_id' => $acc, 'contact_id' => $first + $i - 1, 'status' => 'new', 'source' => 'manual', 'created_at' => $now, 'updated_at' => $now], $n);
        $this->trace('seeded');

        $this->assertFlatList($owner, '/api/crm/leads');
        $this->trace('leads list');
        $this->assertFlatList($owner, '/api/crm/leads?search=Contact%201999');
        $this->trace('leads search');
        $this->assertFlatList($owner, '/api/crm/contacts');
        $this->trace('contacts list');
        $this->assertFlatList($owner, '/api/dashboard/overview?x=1', 5.0);

        $this->assertSame($n, $this->exportLines($owner, '/api/crm/leads/export'));
        $this->trace('dashboard + leads export');
        $this->assertGreaterThanOrEqual($n, $this->exportLines($owner, '/api/crm/contacts/export'));
        $this->trace('contacts export');

        // A full import file (the per-file maximum) on top of 20k leads, within budget; a second run duplicates nothing.
        $file = fn () => $this->csv(['name', 'phone'], (function () {
            for ($i = 1; $i <= 1000; $i++) {
                yield ["Imported {$i}", '9180'.str_pad((string) $i, 8, '0', STR_PAD_LEFT)];
            }
        })(), 'leads.csv');
        [$res, , $secs] = $this->measure(fn () => $this->as($owner)->post('/api/crm/leads/import', ['file' => $file()], ['Accept' => 'application/json']));
        $res->assertSuccessful();
        $this->assertSame(1000, $res->json('created'), Str::limit($res->getContent(), 300));
        $this->assertLessThan(60.0, $secs, "lead import took {$secs}s");
        $this->trace('lead import');
        $again = $this->as($owner)->post('/api/crm/leads/import', ['file' => $file()], ['Accept' => 'application/json'])->assertSuccessful();
        $this->assertSame(0, $again->json('created'));
        $this->assertSame($n + 1000, DB::table('crm_leads')->where('account_id', $acc)->count());
    }

    public function test_message_logs_with_forty_thousand_rows(): void
    {
        $owner = $this->owner('starter');
        $acc = $owner->account_id;
        MessageDispatchLog::record($acc, 'alert', '919000000001', true);
        $sample = (array) DB::table('message_dispatch_logs')->where('account_id', $acc)->first();
        unset($sample['id']);
        $n = 40000;
        $this->bulkInsert('message_dispatch_logs', fn ($i) => [...$sample, 'recipient_phone' => '9190'.str_pad((string) $i, 8, '0', STR_PAD_LEFT)], $n - 1);

        $this->assertFlatList($owner, '/api/message-logs');
        $this->assertFlatList($owner, '/api/message-logs?search=919000');
        $this->assertFlatList($owner, '/api/dashboard/overview?x=1', 5.0);
        $this->assertSame($n, $this->exportLines($owner, '/api/message-logs/export', 60.0));
    }

    public function test_contact_group_with_a_five_thousand_member_import(): void
    {
        $owner = $this->owner('starter');
        $group = $this->as($owner)->postJson('/api/groups/create', ['name' => 'Big list', 'contacts' => [['phone_number' => '919000000001']]])->assertSuccessful()->json('data.id');

        $file = $this->csv(['phone', 'name'], (function () {
            for ($i = 1; $i <= 5000; $i++) {
                yield ['9191'.str_pad((string) $i, 8, '0', STR_PAD_LEFT), "Member {$i}"];
            }
        })(), 'members.csv');
        [$res, , $secs] = $this->measure(fn () => $this->as($owner)->post("/api/groups/{$group}/contacts/import", ['file' => $file], ['Accept' => 'application/json']));
        $res->assertSuccessful();
        $this->assertLessThan(60.0, $secs, "group import took {$secs}s");

        $this->assertFlatList($owner, '/api/groups');
        $this->assertSame(5001, $this->exportLines($owner, "/api/groups/{$group}/contacts/export"));
    }

    public function test_school_with_a_thousand_student_import(): void
    {
        $owner = $this->owner('education');
        $edu = '/api/industry/education';
        $batch = $this->as($owner)->postJson("{$edu}/groups", ['name' => 'Class 5A', 'academic_year' => '2026-27'])->assertSuccessful()->json('data.id');

        $file = $this->csv(['student_name', 'student_phone', 'batch', 'parent_name', 'parent_phone', 'relationship'], (function () {
            for ($i = 1; $i <= 1000; $i++) {
                yield ["Student {$i}", '9192'.str_pad((string) $i, 8, '0', STR_PAD_LEFT), 'Class 5A', "Parent {$i}", '9193'.str_pad((string) $i, 8, '0', STR_PAD_LEFT), 'parent'];
            }
        })(), 'students.csv');
        [$res, , $secs] = $this->measure(fn () => $this->as($owner)->post("{$edu}/students/import", ['file' => $file], ['Accept' => 'application/json']));
        $res->assertSuccessful();
        $this->assertLessThan(120.0, $secs, "student import took {$secs}s");
        $this->assertSame(1000, (int) $res->json('created'), Str::limit($res->getContent(), 300));

        // A fee on every student, then the school-wide lists, dashboard and exports.
        $item = $this->as($owner)->postJson("{$edu}/fee-items", ['name' => 'Tuition', 'amount' => '1500.00'])->assertSuccessful()->json('data.id');
        $students = DB::table('education_students')->where('account_id', $owner->account_id)->pluck('id');
        foreach ($students->take(300) as $sid) {
            $this->as($owner)->postJson("{$edu}/students/{$sid}/fees", ['charge_item_id' => $item, 'due_date' => '2026-12-31'])->assertSuccessful();
        }

        $this->assertFlatList($owner, "{$edu}/students");
        $this->assertFlatList($owner, "{$edu}/students?group_id={$batch}");
        $this->assertFlatList($owner, '/api/dashboard/overview?x=1', 5.0);
        $this->assertSame(1000, $this->exportLines($owner, "{$edu}/students/export"));
        $this->assertSame(300, $this->exportLines($owner, "{$edu}/fee-dues/export"));
        $this->as($owner)->getJson("{$edu}/groups/{$batch}/attendance?date=".now()->toDateString())->assertOk();
    }
}
