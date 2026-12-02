<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\CrmLead;
use App\Models\Role;
use App\Models\User;
use App\Support\PermissionMatrix;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * 2026-12-02 (owner request) - Team → Roles: each client makes its own roles with View / Create / Edit / Delete
 * per module; access by role only; the ticks are enforced on the API.
 */
class ClientRolesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    private function superAdmin(): User
    {
        $u = User::factory()->create(['account_id' => null]);
        $u->assignRole('super_admin');

        return $u;
    }

    private function clientOnPlan(string $plan, string $email): Account
    {
        $id = $this->as($this->superAdmin())->postJson('/api/admin/accounts', [
            'company_name' => "Client {$email}", 'admin_name' => 'Owner', 'admin_email' => $email,
            'admin_password' => 'secret-pass', 'primary_phone' => '9800000000', 'admin_phone' => '9800000001',
            'module_assignment' => 'both', 'plan_key' => $plan, 'payment_method' => 'cash',
        ])->assertCreated()->json('id');

        return Account::findOrFail($id);
    }

    private function ownerOf(Account $a): User
    {
        return User::where('account_id', $a->id)->orderBy('id')->firstOrFail();
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u);
    }

    /** A team member with exactly this client role. */
    private function memberWith(Account $a, int $roleId, string $email): User
    {
        $this->as($this->ownerOf($a))->postJson('/api/team/users', [
            'name' => 'Member', 'email' => $email, 'password' => 'secret-pass',
            'role_names' => [Role::findOrFail($roleId)->name],
        ])->assertCreated();

        return User::where('email', $email)->firstOrFail();
    }

    public function test_an_admin_creates_edits_and_deletes_a_role_from_the_plans_modules(): void
    {
        $a = $this->clientOnPlan('meta_ads_crm', 'owner@a.test');
        $owner = $this->ownerOf($a);

        $index = $this->as($owner)->getJson('/api/team/access-roles')->assertOk();
        $modules = collect($index->json('modules'))->pluck('key');
        $this->assertContains('lead_crm', $modules);
        $this->assertContains('meta_ads', $modules);
        $this->assertNotContains('education', $modules, 'only what the plan includes');
        $this->assertNotContains('send_alert', $modules, 'Ads + CRM sends no bulk WhatsApp');
        $this->assertContains('admin', collect($index->json('built_in'))->pluck('name'));

        $id = $this->as($owner)->postJson('/api/team/access-roles', [
            'label' => 'Telecaller', 'description' => 'Calls leads', 'permissions' => ['lead_crm.create'],
        ])->assertCreated()->assertJsonPath('data.label', 'Telecaller')->json('data.id');
        $role = Role::findOrFail($id);
        $this->assertSame($a->id, $role->account_id);
        $this->assertStringStartsWith('acct'.$a->id.'-r-', $role->name);
        $this->assertEqualsCanonicalizing(['lead_crm.create', 'lead_crm.view', 'manage-crm'], $role->permissions->pluck('name')->all(), 'view is implied, the route permission is added');

        $this->as($owner)->postJson('/api/team/access-roles', ['label' => 'telecaller', 'permissions' => ['lead_crm.view']])->assertStatus(422)->assertJsonValidationErrors('label');
        $this->as($owner)->postJson('/api/team/access-roles', ['label' => 'X', 'permissions' => ['education.view']])->assertStatus(422)->assertJsonValidationErrors('permissions');
        $this->as($owner)->postJson('/api/team/access-roles', ['label' => 'X', 'permissions' => ['manage-accounts']])->assertStatus(422);
        $this->as($owner)->postJson('/api/team/access-roles', ['label' => 'X', 'permissions' => []])->assertStatus(422);

        $this->as($owner)->putJson("/api/team/access-roles/{$id}", ['label' => 'Senior telecaller', 'permissions' => ['lead_crm.view', 'lead_crm.update', 'meta_ads.view']])
            ->assertOk()->assertJsonPath('data.label', 'Senior telecaller');
        $this->assertContains('launch-meta-ads', Role::findOrFail($id)->permissions->pluck('name')->all());
        $this->assertNotContains('lead_crm.create', Role::findOrFail($id)->permissions->pluck('name')->all());

        $member = $this->memberWith($a, $id, 'm@a.test');
        $this->as($owner)->deleteJson("/api/team/access-roles/{$id}")->assertStatus(422);
        $member->syncRoles(['user']);
        $this->as($owner)->deleteJson("/api/team/access-roles/{$id}")->assertOk();
        $this->assertNull(Role::find($id));
    }

    public function test_one_clients_roles_are_invisible_and_unusable_for_another(): void
    {
        $a = $this->clientOnPlan('meta_ads_crm', 'owner@a.test');
        $b = $this->clientOnPlan('meta_ads_crm', 'owner@b.test');
        $roleA = $this->as($this->ownerOf($a))->postJson('/api/team/access-roles', ['label' => 'Viewer', 'permissions' => ['lead_crm.view']])->json('data.id');

        $ownerB = $this->ownerOf($b);
        $this->assertSame([], $this->as($ownerB)->getJson('/api/team/access-roles')->json('roles'));
        $this->assertNotContains(Role::find($roleA)->name, collect($this->as($ownerB)->getJson('/api/team/roles')->json('data'))->pluck('name'));
        $this->as($ownerB)->putJson("/api/team/access-roles/{$roleA}", ['label' => 'Hacked', 'permissions' => ['lead_crm.view']])->assertNotFound();
        $this->as($ownerB)->deleteJson("/api/team/access-roles/{$roleA}")->assertNotFound();
        $this->as($ownerB)->postJson('/api/team/users', [
            'name' => 'X', 'email' => 'x@b.test', 'password' => 'secret-pass', 'role_names' => [Role::find($roleA)->name],
        ])->assertStatus(422);
        $this->assertSame('Viewer', Role::find($roleA)->label);
    }

    public function test_the_ticks_are_enforced_on_the_api(): void
    {
        $a = $this->clientOnPlan('meta_ads_crm', 'owner@a.test');
        $owner = $this->ownerOf($a);
        $viewer = $this->memberWith($a, $this->as($owner)->postJson('/api/team/access-roles', ['label' => 'Viewer', 'permissions' => ['lead_crm.view']])->json('data.id'), 'v@a.test');
        $maker = $this->memberWith($a, $this->as($owner)->postJson('/api/team/access-roles', ['label' => 'Maker', 'permissions' => ['lead_crm.create']])->json('data.id'), 'c@a.test');

        $this->as($viewer)->getJson('/api/crm/leads')->assertOk();
        $this->as($viewer)->postJson('/api/crm/leads', ['phone_number' => '919000000001', 'name' => 'X'])
            ->assertForbidden()->assertJsonPath('error_code', 'ROLE_ACTION_DENIED')->assertJsonPath('action', 'create');
        $this->assertSame(0, CrmLead::where('account_id', $a->id)->count());

        $this->as($maker)->postJson('/api/crm/leads', ['phone_number' => '919000000001', 'name' => 'X'])->assertCreated();
        $lead = CrmLead::where('account_id', $a->id)->firstOrFail();
        $this->as($maker)->deleteJson("/api/crm/leads/{$lead->id}")->assertForbidden()->assertJsonPath('action', 'delete');

        // Modules the role never got stay closed (route permission missing, or the action check).
        $this->as($viewer)->getJson('/api/social/ads/dashboard')->assertForbidden();
        $this->as($viewer)->getJson('/api/team/users')->assertForbidden();
        $this->as($viewer)->getJson('/api/team/access-roles')->assertForbidden();

        // The owner (built-in admin) is not affected by the matrix.
        $this->as($owner)->deleteJson("/api/crm/leads/{$lead->id}")->assertSuccessful();
    }

    /** "need edit permission for admin": a client edits a built-in role for its own team only. */
    public function test_a_client_edits_a_built_in_role_for_its_own_team_only(): void
    {
        $a = $this->clientOnPlan('meta_ads_crm', 'owner@a.test');
        $b = $this->clientOnPlan('meta_ads_crm', 'owner@b.test');
        $ownerA = $this->ownerOf($a);
        $ownerB = $this->ownerOf($b);
        // Given the role BEFORE the edit: picks up the client's version anyway.
        $this->as($ownerA)->postJson('/api/team/users', ['name' => 'S', 'email' => 's@a.test', 'password' => 'secret-pass', 'role_names' => ['sales']])->assertCreated();
        $this->as($ownerB)->postJson('/api/team/users', ['name' => 'S', 'email' => 's@b.test', 'password' => 'secret-pass', 'role_names' => ['sales']])->assertCreated();
        $salesA = User::where('email', 's@a.test')->firstOrFail();
        $salesB = User::where('email', 's@b.test')->firstOrFail();

        // Narrow Sales for A to "view CRM".
        $this->as($ownerA)->putJson('/api/team/access-roles/built-in/sales', ['permissions' => ['lead_crm.view']])->assertOk();
        $row = collect($this->as($ownerA)->getJson('/api/team/access-roles')->assertOk()->json('built_in'))->firstWhere('name', 'sales');
        $this->assertTrue($row['customized']);
        $this->assertSame(['lead_crm.view'], $row['permissions']);
        $this->assertSame(1, $row['users_count']);
        // The edited copy is not a custom role and not offered on its own.
        $this->assertSame([], $this->as($ownerA)->getJson('/api/team/access-roles')->json('roles'));
        $this->assertNotContains(\App\Support\RoleOverrides::nameFor($a->id, 'sales'), collect($this->as($ownerA)->getJson('/api/team/roles')->json('data'))->pluck('name')->all());

        $this->as($salesA)->getJson('/api/crm/leads')->assertOk();
        $this->as($salesA)->postJson('/api/crm/leads', ['phone_number' => '919000000001', 'name' => 'X'])->assertForbidden()->assertJsonPath('error_code', 'ROLE_ACTION_DENIED');
        $this->as($salesA)->getJson('/api/crm/payments')->assertForbidden();
        $this->assertNotContains('manage-crm-payments', $this->as($salesA)->getJson('/api/auth/me')->json('permissions'));
        // Client B's Sales is untouched.
        $this->as($salesB)->postJson('/api/crm/leads', ['phone_number' => '919000000002', 'name' => 'Y'])->assertCreated();
        $this->assertFalse(collect($this->as($ownerB)->getJson('/api/team/access-roles')->json('built_in'))->firstWhere('name', 'sales')['customized']);

        // Widen User for A beyond the default: a User can now add leads.
        $this->as($ownerA)->postJson('/api/team/users', ['name' => 'U', 'email' => 'u@a.test', 'password' => 'secret-pass', 'role_names' => ['user']])->assertCreated();
        $userA = User::where('email', 'u@a.test')->firstOrFail();
        $this->as($userA)->postJson('/api/crm/leads', ['phone_number' => '919000000003', 'name' => 'Z'])->assertForbidden();
        $this->as($ownerA)->putJson('/api/team/access-roles/built-in/user', ['permissions' => ['lead_crm.create']])->assertOk();
        $this->as($userA)->postJson('/api/crm/leads', ['phone_number' => '919000000003', 'name' => 'Z'])->assertCreated();

        // Back to the default.
        $this->as($ownerA)->deleteJson('/api/team/access-roles/built-in/sales')->assertOk();
        $this->as($salesA)->postJson('/api/crm/leads', ['phone_number' => '919000000004', 'name' => 'W'])->assertCreated();
        $this->as($ownerA)->deleteJson('/api/team/access-roles/built-in/sales')->assertNotFound();
    }

    public function test_admin_can_be_edited_but_never_loses_team_access(): void
    {
        $a = $this->clientOnPlan('meta_ads_crm', 'owner@a.test');
        $owner = $this->ownerOf($a);
        $lead = $this->as($owner)->postJson('/api/crm/leads', ['phone_number' => '919000000001', 'name' => 'X'])->assertCreated()->json('data.id') ?? CrmLead::where('account_id', $a->id)->value('id');

        $this->as($owner)->putJson('/api/team/access-roles/built-in/admin', ['permissions' => ['lead_crm.view', 'lead_crm.create']])->assertOk();
        $row = collect($this->as($owner)->getJson('/api/team/access-roles')->assertOk()->json('built_in'))->firstWhere('name', 'admin');
        foreach (['team.view', 'team.create', 'team.update', 'team.delete'] as $kept) {
            $this->assertContains($kept, $row['permissions']);
        }
        $this->as($owner)->deleteJson("/api/crm/leads/{$lead}")->assertForbidden()->assertJsonPath('action', 'delete');
        $this->as($owner)->getJson('/api/social/ads/dashboard')->assertForbidden();
        // Still an admin for everything outside the matrix (team owner protection, tenant scope).
        $this->assertTrue($owner->fresh()->hasRole('admin'));

        // A non-admin cannot touch Admin, nor the built-in role they have themselves.
        $this->as($owner)->postJson('/api/team/users', ['name' => 'S', 'email' => 's@a.test', 'password' => 'secret-pass', 'role_names' => ['social_marketer']])->assertCreated();
        $sm = User::where('email', 's@a.test')->firstOrFail();
        $this->as($sm)->putJson('/api/team/access-roles/built-in/admin', ['permissions' => ['lead_crm.view']])->assertForbidden();
        $this->as($sm)->putJson('/api/team/access-roles/built-in/social_marketer', ['permissions' => ['lead_crm.view']])->assertForbidden();
        $this->as($owner)->putJson('/api/team/access-roles/built-in/agent', ['permissions' => ['lead_crm.view']])->assertNotFound();
        $this->as($owner)->putJson('/api/team/access-roles/built-in/admin', ['permissions' => ['education.view']])->assertStatus(422);

        $this->as($owner)->deleteJson('/api/team/access-roles/built-in/admin')->assertOk();
        $this->as($owner)->deleteJson("/api/crm/leads/{$lead}")->assertSuccessful();
    }

    public function test_nobody_can_promote_themselves(): void
    {
        $a = $this->clientOnPlan('meta_ads_crm', 'owner@a.test');
        $owner = $this->ownerOf($a);
        $managerRole = $this->as($owner)->postJson('/api/team/access-roles', ['label' => 'Team lead', 'permissions' => ['team.view', 'team.create', 'team.update', 'lead_crm.view']])->json('data.id');
        $lead = $this->memberWith($a, $managerRole, 'lead@a.test');

        // Can make a role only with what its own role has.
        $this->as($lead)->postJson('/api/team/access-roles', ['label' => 'Viewer', 'permissions' => ['lead_crm.view']])->assertCreated();
        $this->as($lead)->postJson('/api/team/access-roles', ['label' => 'Deleter', 'permissions' => ['lead_crm.delete']])->assertStatus(422)->assertJsonValidationErrors('permissions');
        // Cannot edit its own role.
        $this->as($lead)->putJson("/api/team/access-roles/{$managerRole}", ['label' => 'Team lead', 'permissions' => ['lead_crm.delete']])->assertForbidden();
        // Cannot hand out admin.
        $this->as($lead)->postJson('/api/team/users', ['name' => 'X', 'email' => 'x@a.test', 'password' => 'secret-pass', 'role_names' => ['admin']])->assertStatus(422);
        // A client role is given alone.
        $this->as($owner)->postJson('/api/team/users', ['name' => 'Y', 'email' => 'y@a.test', 'password' => 'secret-pass', 'role_names' => [Role::find($managerRole)->name, 'user']])
            ->assertStatus(422)->assertJsonValidationErrors('role_names');
    }

    public function test_the_old_per_person_grants_become_a_role_with_the_same_access(): void
    {
        $a = $this->clientOnPlan('meta_ads_crm', 'owner@a.test');
        $member = User::factory()->create(['account_id' => $a->id, 'name' => 'Ravi']);
        $member->assignRole('user');
        $member->givePermissionTo('manage-crm');
        $before = $member->getAllPermissions()->pluck('name')->sort()->values()->all();

        (require database_path('migrations/2026_12_02_170000_client_roles_and_permission_matrix.php'))->up();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $member = User::findOrFail($member->id);

        $this->assertSame(0, DB::table('model_has_permissions')->where('model_id', $member->id)->count(), 'no per-person grants left');
        $role = $member->roles()->firstOrFail();
        $this->assertSame($a->id, $role->account_id);
        $this->assertSame('User — Ravi', $role->label);
        $this->assertSame(1, $member->roles()->count());
        foreach ($before as $p) {
            $this->assertTrue($member->hasPermissionTo($p), "kept {$p}");
        }
        $this->assertTrue($member->hasPermissionTo('lead_crm.delete'), 'the matrix ticks match what manage-crm allowed');
        $this->as($member)->getJson('/api/crm/leads')->assertOk();
    }

    public function test_every_prefix_a_role_permission_opens_is_owned_by_a_module(): void
    {
        $grants = collect(PermissionMatrix::MODULES)->flatMap(fn ($m) => collect($m['grants'])->flatten())->unique();
        $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/'));
        $missing = [];
        foreach ($routes as $route) {
            $perms = collect($route->gatherMiddleware())->filter(fn ($m) => is_string($m) && str_starts_with($m, 'permission:'))
                ->flatMap(fn ($m) => explode('|', substr($m, 11)));
            if ($perms->isEmpty() || $perms->diff($grants)->count() === $perms->count()) {
                continue; // no permission a client role could hold
            }
            $path = substr($route->uri(), 4);
            if (PermissionMatrix::moduleForPath($path) === null) {
                $missing[] = $route->uri();
            }
        }
        $this->assertSame([], array_values(array_unique($missing)), 'a route a client role can reach must belong to a matrix module');
        $this->assertTrue(Permission::where('name', 'lead_crm.view')->exists());
    }
}
