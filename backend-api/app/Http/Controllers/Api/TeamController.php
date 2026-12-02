<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Models\Role;

/**
 * UI overhaul (Team Users page) — tenant Admin manages the sub-users that
 * belong to their own account_id. Mirrors AccountController::store()'s
 * User::create()+assignRole() pattern for the initial Admin, and
 * RoleController's existing GET /api/roles for the role picker (already
 * available to any Admin — Admin holds manage-roles per RolePermissionSeeder).
 *
 * KNOWN GAP (disclosed): there is no mail/notification infrastructure
 * anywhere in this codebase (confirmed by inspection — no Mailable, no
 * queued notification classes), so "invite" here means immediate account
 * creation with an admin-chosen password, not an emailed invite link. A
 * future module can add that without changing this endpoint's contract.
 */
class TeamController extends Controller
{
    use ResolvesTenantAccount;

    // 2026-12-02 (owner request): access is by role only. The per-person permission matrix
    // (MANAGED_PERMISSIONS, GET/PATCH /team/users/{id}/permissions) was replaced by client roles
    // (ClientRoleController); the migration 2026_12_02_170000 turned existing per-person grants into roles.

    /**
     * Platform permissions (QA fixes, 2026-10-14). A role carrying any of
     * these is platform staff, never assignable from a tenant's team page —
     * otherwise a Client Admin could hand a team member e.g. 'agent' and
     * with it every tenant on the platform.
     */
    private const PLATFORM_PERMISSIONS = [
        'manage-accounts',
        'manage-billing-settings',
        'manage-social-settings',
        'manage-ai-settings',
        'manage-templates',
        'view-activity-logs',
    ];

    /**
     * GET /api/team/users — every user on the caller's account, including
     * the account owner. Super Admin with no ?account_id= selected gets a
     * GLOBAL roster instead of a 422: every user on every tenant, each row
     * labelled with its account, so the Team Users page can render a
     * cross-tenant table rather than a red error banner.
     */
    public function index(Request $request): JsonResponse
    {
        $account = $this->resolveAccount($request);

        // 2026-12-02 (owner: "where pages take time, add pagination"): the Super Admin roster sent every user on the
        // platform (5,000+ rows, 1.2 MB) for the page to filter and slice. With ?page or ?per_page it is filtered,
        // sorted and paged here instead. Without them the old full list is returned, for any other caller.
        if ($request->hasAny(['page', 'per_page'])) {
            return $this->pagedIndex($request, $account);
        }

        if (! $account) {
            $users = User::whereNotNull('account_id')
                ->with(['roles' => fn ($q) => $q->whereNull('base_role')->select('roles.id', 'roles.name', 'roles.label', 'roles.account_id'), 'account:id,company_name'])
                ->orderBy('account_id')
                ->orderBy('name')
                ->get(['id', 'account_id', 'name', 'email', 'phone_number', 'is_active', 'created_at']);

            return response()->json(['data' => $users, 'scope' => 'global']);
        }

        $users = User::where('account_id', $account->id)
            ->with(['roles' => fn ($q) => $q->whereNull('base_role')->select('roles.id', 'roles.name', 'roles.label', 'roles.account_id')])
            ->orderBy('name')
            ->get(['id', 'account_id', 'name', 'email', 'phone_number', 'is_active', 'created_at']);

        return response()->json(['data' => $users, 'scope' => 'account']);
    }

    /**
     * One page of GET /api/team/users. Filters: search (name or email), role, status (active|inactive),
     * client_id (global scope only), from / to (joined date, calendar days). Adds `scope` and `account_total`
     * (the account's full headcount, for the user-limit check; null in global scope).
     */
    private function pagedIndex(Request $request, ?Account $account): JsonResponse
    {
        $f = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'role' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:active,inactive'],
            'client_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $roles = ['roles' => fn ($q) => $q->whereNull('base_role')->select('roles.id', 'roles.name', 'roles.label', 'roles.account_id')];
        $query = $account
            ? User::where('account_id', $account->id)->with($roles)->orderBy('name')
            : User::whereNotNull('account_id')->with($roles + ['account:id,company_name'])->orderBy('account_id')->orderBy('name')
                ->when($f['client_id'] ?? null, fn ($q, $id) => $q->where('account_id', $id));

        $query
            ->when($f['search'] ?? null, function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like));
            })
            ->when($f['role'] ?? null, fn ($q, $role) => $q->whereHas('roles', fn ($r) => $r->where('name', $role)))
            ->when(($f['status'] ?? null) === 'active', fn ($q) => $q->where('is_active', true))
            ->when(($f['status'] ?? null) === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d.' 00:00:00'))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', $d.' 23:59:59'))
            ->orderBy('id');

        $page = $query->paginate((int) ($f['per_page'] ?? 15), ['id', 'account_id', 'name', 'email', 'phone_number', 'is_active', 'created_at']);

        return response()->json($page->toArray() + [
            'scope' => $account ? 'account' : 'global',
            'account_total' => $account ? User::where('account_id', $account->id)->count() : null,
        ]);
    }

    /**
     * POST /api/team/users — creates a new sub-user under the caller's own
     * account_id (never accepted from the client) and assigns one or more
     * roles (Multi-Role Assignment — Spatie's HasRoles::assignRole()
     * already accepts an array natively; this was previously validated
     * and assigned as a single 'role_name' string, confirmed by reading
     * this method before this edit). Assigning 'super_admin' is blocked —
     * that role carries no account_id and is reserved for platform staff
     * provisioned outside this endpoint.
     */
    public function store(Request $request): JsonResponse
    {
        // Super Admin / Client Admin RBAC boundary refactor — "Super Admin
        // ONLY provisions the Client Account and its SINGLE Primary
        // Client Admin during account setup" (that happens via
        // AccountController::store(), a completely separate endpoint).
        // Super Admin MUST NOT create regular team users here, even for a
        // tenant they've selected via ?account_id=.
        if ($request->attributes->get('is_super_admin')) {
            return response()->json([
                'message' => 'Super Admin cannot create team users directly. Ask the Client Admin to add team members to their own account.',
            ], 403);
        }

        $account = $this->requireAccount($request, 'Select a client/tenant account to add a team member to (pass ?account_id=).');

        if (! $account->hasModuleEnabled('team_management')) {
            return response()->json([
                'message' => 'User management has been disabled for your account by the Super Admin.',
            ], 403);
        }

        // Super Admin Client Provisioning refactor — User Limits. Checked
        // for EVERY caller, Super Admin included (unlike the module-toggle
        // check above, a seat cap is a provisioning limit Super Admin set
        // deliberately for this client, not a self-controlled toggle they
        // should be able to bypass while managing that tenant's team).
        if ($account->hasReachedUserLimit()) {
            return response()->json([
                'message' => 'User limit reached: your account allows '.$account->userLimit().' users. Upgrade your plan or contact us for more users.',
                // The same code as every other plan limit (QA fixes, 2026-10-14).
                'error_code' => 'PLAN_LIMIT_REACHED',
                'limit' => 'max_users',
            ], 403);
        }

        // Admin Role Assignment Restriction (see roles()'s own docblock
        // for the full rationale) — 'agent' is never assignable by
        // anyone here; 'admin' is additionally excluded for a plain
        // Client Admin caller but allowed for an Agent caller, who may
        // add a co-Admin to one of its own clients' teams.
        //
        // Deliberately keyed off the CALLER's own account (like roles()
        // above), NOT $account (the resolved TARGET tenant) — since the
        // Agent Client-Switcher lets an Agent act AS one of its own
        // Sub-Clients via ?account_id=, $account here is that Sub-Client
        // (account_type 'client') while the caller is still the Agent.
        // Keying off $account instead would wrongly strip 'admin' from
        // an Agent inviting a co-Admin into its own Sub-Client's team.
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', Rule::unique('users', 'email')],
            'phone_number' => ['nullable', 'string', 'max:32'],
            'password' => ['required', 'string', 'min:8'],
            'role_names' => ['required', 'array', 'min:1'],
            'role_names.*' => ['string', 'distinct', Rule::in($this->assignableRoleNames($request, $account->id))],
        ]);
        $this->assertOneClientRole($data['role_names']);

        $user = User::create([
            'account_id' => $account->id,
            'name' => $data['name'],
            'email' => $data['email'],
            'phone_number' => $data['phone_number'] ?? null,
            'password' => $data['password'],
            'is_active' => true,
        ]);
        $user->assignRole($data['role_names']);
        \App\Support\RoleOverrides::sync($user); // the client's edited copy of a built-in role it was given

        // "team.member_added" master template — tells the new member where to log in (never the password).
        $mailer = app(\App\Services\Mail\SystemMailer::class);
        $mailer->sendLater('team.member_added', $user->email, [
            'name' => $user->name,
            'company_name' => $account->company_name,
            'added_by' => $request->user()->name,
            'email' => $user->email,
            'login_url' => $mailer->url('/login'),
            'reset_url' => $mailer->url('/forgot-password'),
        ], [], $account->id, $user->name);

        return response()->json([
            'message' => 'Team member added.',
            'data' => $user->load(['roles' => fn ($q) => $q->whereNull('base_role')->select('roles.id', 'roles.name', 'roles.label', 'roles.account_id')]),
        ], 201);
    }

    /**
     * PATCH /api/team/users/{id} — edits a sub-user's name/email/role.
     * Client Management & Account Deactivation Engine — TeamUsersPage's
     * "Edit User" action. Deliberately excludes password (ResetPasswordModal
     * / AdminUserController::changePassword already own that, Super-Admin-
     * only) and excludes is_active (toggle() above already owns that).
     * Same account-owner protection as toggle()/destroy(): the account
     * owner's role can't be changed here, since that could silently strip
     * their Admin access with no ownership-transfer flow to replace it.
     * Multi-Role Assignment — see store()'s docblock; syncRoles() already
     * accepts an array natively.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        // Super Admin Edit & Deactivation Capabilities refactor — Super
        // Admin MAY now edit any tenant's team member directly (name,
        // email, phone, role) via ?account_id=, exactly like every other
        // cross-tenant action already on this controller's read
        // endpoints. Only the Granular Permission Matrix
        // (permissions()/updatePermissions() below) stays exclusively
        // Client Admin's — see this refactor's audit report.
        $account = $this->requireAccount($request, 'Select a client/tenant account to manage its team (pass ?account_id=).');

        $user = User::where('account_id', $account->id)->find($id);
        abort_if(! $user, 404, 'Team member not found.');
        abort_if($account->owner?->id === $user->id, 422, "The account owner's details cannot be edited here.");
        $this->assertCanManageMember($request, $user);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($user->id)],
            'phone_number' => ['nullable', 'string', 'max:32'],
            'role_names' => ['required', 'array', 'min:1'],
            // Same assignable set as store() (QA fixes, 2026-10-14: 'agent' and
            // platform roles were assignable here, which let a Client Admin make
            // a team member a platform-wide agent).
            'role_names.*' => ['string', 'distinct', Rule::in($this->assignableRoleNames($request, $account->id))],
        ]);
        $this->assertOneClientRole($data['role_names']);

        // Nobody changes their own roles (self-promotion).
        $current = $user->getRoleNames()->sort()->values()->all();
        $wanted = collect($data['role_names'])->sort()->values()->all();
        abort_if($request->user()->id === $user->id && $current !== $wanted, 403, 'You cannot change your own roles.');

        $user->forceFill([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone_number' => $data['phone_number'] ?? null,
        ])->save();
        $user->syncRoles($data['role_names']);
        \App\Support\RoleOverrides::sync($user);

        return response()->json(['message' => 'Team member updated.', 'data' => $user->fresh()->load(['roles' => fn ($q) => $q->whereNull('base_role')->select('roles.id', 'roles.name', 'roles.label', 'roles.account_id')])]);
    }

    /**
     * PATCH /api/team/users/{id}/toggle — activate/deactivate a sub-user.
     * Blocked on the account owner (Account::owner — the oldest Admin) so
     * an Admin can't lock themselves or the account's original owner out;
     * revoking access for a specific admin is a role change, not a status
     * flip, and out of this endpoint's scope.
     */
    public function toggle(Request $request, int $id): JsonResponse
    {
        // Super Admin Edit & Deactivation Capabilities refactor — Super
        // Admin MAY now deactivate/activate any tenant's team member
        // directly via ?account_id=. Only the Granular Permission Matrix
        // stays exclusively Client Admin's — see this refactor's audit
        // report.
        $account = $this->requireAccount($request, 'Select a client/tenant account to manage its team (pass ?account_id=).');

        $user = User::where('account_id', $account->id)->find($id);
        abort_if(! $user, 404, 'Team member not found.');
        abort_if($account->owner?->id === $user->id, 422, "The account owner's access cannot be revoked here.");
        // Admin Self-Preservation — a caller can never deactivate their
        // own row, preventing an accidental self-lockout (mirrors the
        // equivalent guard in destroy() below). Super Admin's own user
        // row is never resolvable as $user here (Super Admin has no
        // account_id, so it can never match `where('account_id', ...)`),
        // so this guard only ever fires for a Client Admin acting on
        // their own row.
        abort_if($request->user()->id === $user->id, 403, 'You cannot deactivate or remove your own account.');
        $this->assertCanManageMember($request, $user);

        $user->forceFill(['is_active' => ! $user->is_active])->save();
        // A deactivated member is signed out everywhere at once (QA fixes, 2026-10-14).
        if (! $user->is_active) {
            $user->tokens()->delete();
        }

        return response()->json(['message' => 'Team member status updated.', 'data' => $user->fresh()->load(['roles' => fn ($q) => $q->whereNull('base_role')->select('roles.id', 'roles.name', 'roles.label', 'roles.account_id')])]);
    }

    /**
     * DELETE /api/team/users/{id} — removes a sub-user. Same account-owner
     * protection as toggle(); also blocks a user from deleting their own
     * account (they should use logout, not this endpoint, to end their
     * own session).
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        // Super Admin / Client Admin RBAC boundary refactor — Super Admin
        // MUST NOT manage individual team members; that's exclusively
        // Client Admin's (and 'social_marketer''s, per its own pre-existing
        // manage-team grant) job now. Read-only oversight (GET /team/users)
        // is unaffected.
        if ($request->attributes->get('is_super_admin')) {
            return response()->json([
                'message' => 'Super Admin cannot manage individual team members directly. Ask the Client Admin to manage their own team.',
            ], 403);
        }

        $account = $this->requireAccount($request, 'Select a client/tenant account to manage its team (pass ?account_id=).');

        $user = User::where('account_id', $account->id)->find($id);
        abort_if(! $user, 404, 'Team member not found.');
        abort_if($account->owner?->id === $user->id, 422, 'The account owner cannot be removed.');
        // Admin Self-Preservation — 403 (was 422) and unified wording with
        // toggle()'s new self-guard; a self-lockout attempt is an
        // authorization failure, not a validation error.
        abort_if($request->user()->id === $user->id, 403, 'You cannot deactivate or remove your own account.');
        $this->assertCanManageMember($request, $user);

        $user->tokens()->delete();
        $user->delete();

        return response()->json(['message' => 'Team member removed.']);
    }

    /**
     * GET /api/team/roles — assignable roles for the invite form's
     * picker, scoped by the CALLER's own tier (not a flat list):
     *  - 'super_admin' is never assignable here, full stop.
     *  - 'agent' is never assignable by anyone here either: granting
     *    the bare Spatie role without ALSO converting the target
     *    account's account_type to 'agent' does nothing functionally
     *    (callerAgentScopeId()/isNavItemVisible() key off account_type,
     *    not role name) — it would just be a confusing dead option.
     *    Promoting an account to Agent is AccountController::update()'s
     *    job (Existing-Account Conversion), not this endpoint's.
     *  - 'admin' is excluded for a plain Client Admin caller (Primary
     *    Admin creation/addition is reserved for AccountController::
     *    store()'s atomic account+admin creation) but IS offered to an
     *    Agent caller: an Agent already acts as the effective "Super
     *    Admin" for its own Sub-Client tree (manage-accounts), so it
     *    may add an additional/co-Admin to one of its own clients'
     *    teams the same way it could have provisioned one at
     *    account-creation time.
     */
    public function roles(Request $request): JsonResponse
    {
        $account = $this->resolveAccount($request);
        $roles = Role::whereIn('name', $this->assignableRoleNames($request, $account?->id))
            ->orderByRaw('account_id is null desc')->orderByRaw('COALESCE(label, name)')
            ->get(['id', 'name', 'label', 'account_id', 'description'])
            // 2026-12-02 - a client's own roles show their label; `is_custom` tells the picker apart.
            ->map(fn (Role $r) => ['id' => $r->id, 'name' => $r->name, 'label' => $r->displayName(), 'description' => $r->description, 'is_custom' => $r->isClientRole()]);

        return response()->json(['data' => $roles]);
    }

    /** 2026-12-02 - a client role is a person's whole access: it is given alone, never next to another role. */
    private function assertOneClientRole(array $names): void
    {
        $custom = Role::custom()->whereIn('name', $names)->count();
        if ($custom > 0 && count($names) > 1) {
            throw \Illuminate\Validation\ValidationException::withMessages(['role_names' => ['A custom role is given on its own — pick just that role.']]);
        }
    }

    /**
     * Roles the caller may hand out on this team page (QA fixes, 2026-10-14):
     *  - never 'super_admin' or 'agent', and never a role carrying a platform
     *    permission (see PLATFORM_PERMISSIONS);
     *  - 'admin' only for an agent caller (a co-admin for its own client) or
     *    a Super Admin;
     *  - a caller who is not an admin (e.g. social_marketer, which holds
     *    manage-team) may only hand out roles whose permissions it holds itself.
     *
     * @return list<string>
     */
    private function assignableRoleNames(Request $request, ?int $accountId = null): array
    {
        $caller = $request->user();
        $isSuperAdmin = (bool) $request->attributes->get('is_super_admin') || (bool) $caller?->isSuperAdmin();
        $isAgent = ! $isSuperAdmin && $caller?->account?->account_type === 'agent' && $caller->hasRole('agent');
        $isAdmin = $isSuperAdmin || $isAgent || (bool) $caller?->hasRole('admin');
        $callerPermissions = $isAdmin ? null : ($caller ? \App\Support\RoleOverrides::permissionNames($caller) : []);

        // 2026-12-02 - built-in roles, plus THIS client's own roles (never another client's).
        return Role::query()
            ->with('permissions:id,name')
            ->where(fn ($q) => $q->whereNull('account_id')->when($accountId, fn ($q2) => $q2->orWhere('account_id', $accountId)))
            ->whereNull('base_role') // a client's edited copy of a built-in role comes with that role, never on its own
            ->whereNotIn('name', ($isSuperAdmin || $isAgent) ? ['super_admin', 'agent'] : ['super_admin', 'admin', 'agent'])
            ->get()
            ->filter(function (Role $role) use ($callerPermissions): bool {
                $names = $role->permissions->pluck('name')->all();
                if (array_intersect($names, self::PLATFORM_PERMISSIONS) !== []) {
                    return false;
                }

                return $callerPermissions === null || array_diff($names, $callerPermissions) === [];
            })
            ->pluck('name')
            ->values()
            ->all();
    }

    /** A team member holding 'admin' is managed only by an admin, an agent or the Super Admin — never a social_marketer. */
    private function assertCanManageMember(Request $request, User $member): void
    {
        $caller = $request->user();
        if ($request->attributes->get('is_super_admin') || $caller->isSuperAdmin() || $caller->hasRole('admin') || $caller->hasRole('agent')) {
            return;
        }
        abort_if($member->hasRole('admin'), 403, 'Only an admin can manage another admin.');
    }
}
