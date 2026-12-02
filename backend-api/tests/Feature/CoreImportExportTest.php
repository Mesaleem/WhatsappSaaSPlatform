<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\ContactGroup;
use App\Models\MessageDispatchLog;
use App\Models\Subscription;
use App\Models\User;
use App\Support\TabularExport;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 2026-12-02 (owner request) - CSV / Excel export of message logs, group members and the client list, the
 * group-member file import with its sample file, and the shared spreadsheet-safety rule.
 */
class CoreImportExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    private function tenant(array $attrs = []): Account
    {
        $a = Account::factory()->create($attrs);
        Subscription::factory()->create(['account_id' => $a->id]);

        return $a;
    }

    private function userOf(Account $a, string $role = 'admin'): User
    {
        $u = User::factory()->create(['account_id' => $a->id, 'is_active' => true]);
        $u->assignRole($role);

        return $u;
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u);
    }

    /** @return list<list<string>> */
    private function csv(TestResponse $res): array
    {
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $res->streamedContent());
        $lines = array_values(array_filter(preg_split('/\r?\n/', (string) $body), fn ($l) => $l !== ''));

        return array_map(fn ($l) => str_getcsv($l), $lines);
    }

    public function test_cells_a_spreadsheet_would_run_as_a_formula_are_neutralised(): void
    {
        $this->assertSame("'=HYPERLINK(\"http://x\")", TabularExport::cell('=HYPERLINK("http://x")'));
        $this->assertSame("'+91 98", TabularExport::cell('+91 98'));
        $this->assertSame("'@SUM(A1)", TabularExport::cell('@SUM(A1)'));
        $this->assertSame('-250.50', TabularExport::cell('-250.50'), 'a plain negative number stays a number');
        $this->assertSame('Asha', TabularExport::cell('Asha'));
        $this->assertSame('', TabularExport::cell(null));
    }

    // ------------------------------------------------------------------ message logs

    public function test_message_logs_export_is_the_tenants_own_filtered_list(): void
    {
        $a = $this->tenant();
        $b = $this->tenant();
        MessageDispatchLog::record($a->id, 'api', '919800000001', true, messagePreview: 'Hello A');
        MessageDispatchLog::record($a->id, 'api', '919800000002', false, errorReason: 'Bad number', messagePreview: '=cmd()');
        MessageDispatchLog::record($b->id, 'api', '919800000003', true, messagePreview: 'Other tenant');

        $res = $this->as($this->userOf($a))->get('/api/message-logs/export')->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('message-logs-', $res->headers->get('Content-Disposition'));
        $rows = $this->csv($res);
        $this->assertSame(['Date', 'Client', 'Phone', 'Source', 'Status', 'Message', 'Error'], $rows[0]);
        $this->assertCount(3, $rows);
        $phones = array_column(array_slice($rows, 1), 2);
        $this->assertNotContains('919800000003', $phones, 'never another tenant\'s rows');
        $this->assertContains("'=cmd()", array_column(array_slice($rows, 1), 5));

        $failed = $this->csv($this->as($this->userOf($a))->get('/api/message-logs/export?status=failed')->assertOk());
        $this->assertCount(2, $failed);
        $this->assertSame('919800000002', $failed[1][2]);

        $xlsx = $this->as($this->userOf($a))->get('/api/message-logs/export?format=xlsx')->assertOk();
        $this->assertStringContainsString('spreadsheetml', $xlsx->headers->get('Content-Type'));
        $this->assertStringStartsWith('PK', $xlsx->getContent());
    }

    public function test_message_logs_export_needs_the_same_permission_as_the_list(): void
    {
        $a = $this->tenant();
        $user = User::factory()->create(['account_id' => $a->id, 'is_active' => true]); // no role, no view-logs

        $this->as($user)->getJson('/api/message-logs')->assertForbidden();
        $this->as($user)->getJson('/api/message-logs/export')->assertForbidden();
    }

    // ------------------------------------------------------------------ contact group members

    private function group(Account $a, array $attrs = []): ContactGroup
    {
        return ContactGroup::create($attrs + ['account_id' => $a->id, 'name' => 'Vendors', 'group_type' => ContactGroup::GROUP_TYPE_INTERNAL]);
    }

    private function csvFile(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('contacts.csv', $content);
    }

    public function test_group_members_import_from_a_file_and_export_back(): void
    {
        $a = $this->tenant();
        $admin = $this->userOf($a);
        $group = $this->group($a);
        $group->members()->create(['account_id' => $a->id, 'phone_number' => '919800000001', 'name' => 'Old name']);

        $sample = $this->as($admin)->get('/api/groups/contacts/import-template?format=csv')->assertOk();
        $this->assertSame(['phone_number', 'name'], $this->csv($sample)[0]);
        $this->assertStringStartsWith('PK', $this->as($admin)->get('/api/groups/contacts/import-template')->assertOk()->getContent());

        $file = $this->csvFile("Phone,Name\n9800000001,Asha\n+91 98000 00002,Ravi\nabc,Bad\n\n9800000002,Ravi again\n");
        $this->as($admin)->post("/api/groups/{$group->id}/contacts/import", ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('failed', 1)
            ->assertJsonPath('errors.0.line', 4)
            ->assertJsonPath('members_count', 2);
        $this->assertSame('Asha', $group->members()->where('phone_number', '919800000001')->value('name'));

        $rows = $this->csv($this->as($admin)->get("/api/groups/{$group->id}/contacts/export")->assertOk());
        $this->assertSame(['phone_number', 'name', 'added_on'], $rows[0]);
        $this->assertEqualsCanonicalizing(['919800000001', '919800000002'], array_column(array_slice($rows, 1), 0));
    }

    public function test_group_member_import_refuses_bad_files_other_tenants_groups_and_native_groups(): void
    {
        $a = $this->tenant();
        $admin = $this->userOf($a);
        $group = $this->group($a);
        $url = "/api/groups/{$group->id}/contacts/import";

        $this->as($admin)->post($url, ['file' => $this->csvFile("name\nAsha\n")], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'The file needs a phone_number column — download the sample to see the columns.');
        $this->as($admin)->post($url, ['file' => $this->csvFile("phone\nabc\n")], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('failed', 1);
        $this->as($admin)->post($url, ['file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $other = $this->group($this->tenant());
        $this->as($admin)->post("/api/groups/{$other->id}/contacts/import", ['file' => $this->csvFile("phone\n9800000001\n")], ['Accept' => 'application/json'])->assertNotFound();
        $this->as($admin)->get("/api/groups/{$other->id}/contacts/export", ['Accept' => 'application/json'])->assertNotFound();
        $this->assertSame(0, $other->members()->count());

        $native = $this->group($a, ['name' => 'Real WA group', 'group_type' => ContactGroup::GROUP_TYPE_NATIVE]);
        $this->as($admin)->post("/api/groups/{$native->id}/contacts/import", ['file' => $this->csvFile("phone\n9800000001\n")], ['Accept' => 'application/json'])->assertStatus(422);

        $noSend = User::factory()->create(['account_id' => $a->id, 'is_active' => true]);
        $this->as($noSend)->post($url, ['file' => $this->csvFile("phone\n9800000001\n")], ['Accept' => 'application/json'])->assertForbidden();
    }

    // ------------------------------------------------------------------ the Clients list

    public function test_clients_export_follows_the_list_scope(): void
    {
        $super = User::factory()->create(['account_id' => null]);
        $super->assignRole('super_admin');
        $agentAccount = $this->tenant(['account_type' => 'agent', 'company_name' => 'Agent Co']);
        $agent = $this->userOf($agentAccount);
        $agent->assignRole('agent');
        $mine = $this->tenant(['company_name' => 'Agent Client', 'agent_id' => $agentAccount->id, 'account_type' => 'client']);
        $direct = $this->tenant(['company_name' => '=Direct Client', 'account_type' => 'client']);

        $all = array_column(array_slice($this->csv($this->as($super)->get('/api/admin/accounts/export?account_type=client')->assertOk()), 1), 1);
        $this->assertContains('Agent Client', $all);
        $this->assertContains("'=Direct Client", $all);
        $this->assertNotContains('Agent Co', $all, 'account_type=client leaves Agents out');

        $agents = array_column(array_slice($this->csv($this->as($agent)->get('/api/admin/accounts/export')->assertOk()), 1), 1);
        $this->assertContains('Agent Client', $agents);
        $this->assertNotContains("'=Direct Client", $agents, 'an Agent exports only its own clients');

        $this->as($this->userOf($mine))->getJson('/api/admin/accounts/export')->assertForbidden();
    }
}
