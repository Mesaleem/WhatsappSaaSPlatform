<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Role;
use App\Models\User;
use App\Support\PermissionMatrix;
use App\Support\RoleOverrides;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

/**
 * 2026-12-02 (owner request) - Team → Roles: a client creates its own roles and ticks, per module, View / Create /
 * Edit / Delete. Users get access only through a role (the per-person permission screen is gone).
 *
 *   GET    /team/access-roles          the modules this client's plan offers + its roles (built-in ones read-only)
 *   POST   /team/access-roles          { label, description?, permissions: ["lead_crm.view", ...] }
 *   PUT    /team/access-roles/{id}
 *   DELETE /team/access-roles/{id}     refused while people still have the role
 *   PUT    /team/access-roles/built-in/{name}   { permissions } - this client's own version of Admin / User /
 *                                               Sales / Social marketer (RoleOverrides); other clients unaffected
 *   DELETE /team/access-roles/built-in/{name}   back to the default
 *
 * Guarded by the team group (manage-team + module.guard:team_management). Rules:
 *  - only this client's own roles can be changed; a built-in role only as this client's own copy;
 *  - Admin always keeps Team users & roles (nobody locks the client out of this page), and only an admin
 *    (or the client's agent / the Super Admin) changes Admin;
 *  - only modules the client's plan includes can be ticked;
 *  - someone who is not an admin can only give a role what their own role allows (no self-promotion), and
 *    nobody can change the role they hold themselves;
 *  - at most MAX_ROLES roles per client; labels are unique per client.
 */
class ClientRoleController extends Controller
{
    use ResolvesTenantAccount;

    public const MAX_ROLES = 50;

    public function index(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client to manage its roles (pass ?account_id=).');
        $offered = PermissionMatrix::forAccount($account);

        $overrides = RoleOverrides::forAccount($account->id)->load('permissions:id,name');
        $builtIn = Role::builtIn()->whereIn('name', RoleOverrides::EDITABLE)->with('permissions:id,name')->orderBy('name')->get()
            ->map(function (Role $r) use ($offered, $account, $overrides, $request) {
                $copy = $overrides->get($r->name);
                $shown = $this->present($copy ?? $r, $offered, User::where('account_id', $account->id)->role($r->name)->count());

                return [...$shown, 'id' => $r->id, 'name' => $r->name, 'label' => $r->displayName(), 'is_custom' => false,
                    'built_in_name' => $r->name, 'customized' => $copy !== null, 'editable' => $this->canEditBuiltIn($request, $r->name)];
            });
        $own = Role::custom()->ofAccount($account->id)->with('permissions:id,name')->orderBy('label')->get()
            ->map(fn (Role $r) => $this->present($r, $offered, $this->usersWith($r)));

        return response()->json([
            'modules' => $this->modules($offered),
            'roles' => $own->values(),
            'built_in' => $builtIn->values(),
            'can_grant' => $this->grantable($request, $offered),
            'max_roles' => self::MAX_ROLES,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client to manage its roles (pass ?account_id=).');
        abort_if(Role::custom()->ofAccount($account->id)->count() >= self::MAX_ROLES, 422, 'A client can have up to '.self::MAX_ROLES.' roles. Delete one you no longer use.');
        $data = $this->validated($request, $account, null);

        $role = new Role();
        $role->forceFill([
            'account_id' => $account->id,
            'name' => Role::CLIENT_PREFIX.$account->id.'-r-'.Str::lower(Str::random(10)),
            // Permissions are registered on 'web' (seeder / migrations run from the CLI); a request's default guard is 'sanctum'.
            'guard_name' => 'web',
            'label' => $data['label'],
            'description' => $data['description'] ?? null,
        ])->save();
        $role->syncPermissions(PermissionMatrix::expand($data['permissions']));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json(['message' => "Role \"{$role->label}\" created.", 'data' => $this->present($role->fresh('permissions'), PermissionMatrix::forAccount($account), 0)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client to manage its roles (pass ?account_id=).');
        $role = Role::custom()->ofAccount($account->id)->find($id);
        abort_if(! $role, 404, 'Role not found.');
        abort_if($request->user()->roles->contains('id', $role->id), 403, 'You cannot change the role you have yourself. Ask another admin.');
        $data = $this->validated($request, $account, $role);

        $role->forceFill(['label' => $data['label'], 'description' => $data['description'] ?? null])->save();
        $role->syncPermissions(PermissionMatrix::expand($data['permissions']));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json(['message' => "Role \"{$role->label}\" saved.", 'data' => $this->present($role->fresh('permissions'), PermissionMatrix::forAccount($account), $this->usersWith($role))]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client to manage its roles (pass ?account_id=).');
        $role = Role::custom()->ofAccount($account->id)->find($id);
        abort_if(! $role, 404, 'Role not found.');
        $users = $this->usersWith($role);
        abort_if($users > 0, 422, "{$users} team ".($users === 1 ? 'member has' : 'members have').' this role. Give them another role first.');
        $label = $role->label;
        $role->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json(['message' => "Role \"{$label}\" deleted."]);
    }

    /** PUT /team/access-roles/built-in/{name} - this client's own version of a built-in role. */
    public function updateBuiltIn(Request $request, string $name): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client to manage its roles (pass ?account_id=).');
        $base = Role::builtIn()->where('name', $name)->first();
        abort_if(! $base || ! in_array($name, RoleOverrides::EDITABLE, true), 404, 'Role not found.');
        abort_if(! $this->canEditBuiltIn($request, $name), 403, $name === 'admin'
            ? 'Only an admin can change the Admin role.'
            : 'You cannot change the role you have yourself. Ask another admin.');

        // Admin always keeps Team users & roles, so the client can never lock itself out of this page.
        $permissions = $request->input('permissions');
        if ($name === 'admin' && is_array($permissions) && isset(PermissionMatrix::forAccount($account)['team'])) {
            $team = array_map(fn ($a) => "team.{$a}", array_keys(PermissionMatrix::MODULES['team']['actions']));
            $request->merge(['permissions' => array_values(array_unique([...array_filter($permissions, 'is_string'), ...$team]))]);
        }
        $data = $this->validatedPermissions($request, $account);

        $copy = RoleOverrides::forAccount($account->id)->get($name) ?? new Role();
        $copy->forceFill([
            'account_id' => $account->id,
            'name' => RoleOverrides::nameFor($account->id, $name),
            'guard_name' => 'web',
            'label' => $base->displayName(),
            'base_role' => $name,
        ])->save();
        $copy->syncPermissions(PermissionMatrix::expand($data['permissions']));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        RoleOverrides::forget($account->id);
        RoleOverrides::syncAccount($account->id);

        return response()->json(['message' => "{$base->displayName()} role saved for your team."]);
    }

    /** DELETE /team/access-roles/built-in/{name} - back to the default for this client. */
    public function resetBuiltIn(Request $request, string $name): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client to manage its roles (pass ?account_id=).');
        abort_if(! in_array($name, RoleOverrides::EDITABLE, true), 404, 'Role not found.');
        abort_if(! $this->canEditBuiltIn($request, $name), 403, $name === 'admin'
            ? 'Only an admin can change the Admin role.'
            : 'You cannot change the role you have yourself. Ask another admin.');
        $copy = RoleOverrides::forAccount($account->id)->get($name);
        abort_if(! $copy, 404, 'This role already has the default permissions.');

        \Illuminate\Support\Facades\DB::table(config('permission.table_names.model_has_roles', 'model_has_roles'))->where('role_id', $copy->id)->delete();
        $copy->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        RoleOverrides::forget($account->id);

        return response()->json(['message' => ucfirst(str_replace('_', ' ', $name)).' role is back to the default permissions.']);
    }

    // ------------------------------------------------------------------ helpers

    /** Admin is changed only by an admin (or the agent / Super Admin); another built-in role by anyone who does not hold it. */
    private function canEditBuiltIn(Request $request, string $name): bool
    {
        $caller = $request->user();
        $top = $request->attributes->get('is_super_admin') || $caller->isSuperAdmin() || $caller->hasRole('agent') || $caller->hasRole('admin');

        return $top || ($name !== 'admin' && ! $caller->hasRole($name));
    }

    private function usersWith(Role $role): int
    {
        return \Illuminate\Support\Facades\DB::table(config('permission.table_names.model_has_roles', 'model_has_roles'))
            ->where('role_id', $role->id)->where('model_type', User::class)->count();
    }

    /** @return array{label: string, description: ?string, permissions: list<string>} */
    private function validated(Request $request, Account $account, ?Role $role): array
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:60', 'regex:/\S/'],
            'description' => ['nullable', 'string', 'max:255'],
        ], ['label.required' => 'Give the role a name.']);
        $data['label'] = trim(strip_tags($data['label']));
        $data['description'] = isset($data['description']) ? trim(strip_tags($data['description'])) : null;

        $taken = Role::custom()->ofAccount($account->id)->whereRaw('LOWER(label) = ?', [mb_strtolower($data['label'])])
            ->when($role, fn ($q) => $q->whereKeyNot($role->id))->exists();
        if ($taken || in_array(mb_strtolower($data['label']), ['admin', 'super admin', 'super_admin', 'agent'], true)) {
            throw ValidationException::withMessages(['label' => ['You already have a role with this name.']]);
        }

        return [...$data, ...$this->validatedPermissions($request, $account)];
    }

    /** @return array{permissions: list<string>} */
    private function validatedPermissions(Request $request, Account $account): array
    {
        $data = $request->validate([
            'permissions' => ['present', 'array', 'max:200'],
            'permissions.*' => ['string', 'distinct', Rule::in(PermissionMatrix::allFine())],
        ], ['permissions.*.in' => 'That permission does not exist.']);

        $offered = PermissionMatrix::forAccount($account);
        $notInPlan = array_filter($data['permissions'], fn ($p) => ! isset($offered[explode('.', $p, 2)[0]]));
        if ($notInPlan !== []) {
            throw ValidationException::withMessages(['permissions' => ['Your plan does not include: '.implode(', ', array_unique(array_map(fn ($p) => PermissionMatrix::MODULES[explode('.', $p, 2)[0]]['label'], $notInPlan))).'.']]);
        }
        if ($data['permissions'] === []) {
            throw ValidationException::withMessages(['permissions' => ['Tick at least one thing this role can do.']]);
        }

        $grantable = $this->grantable($request, $offered);
        $beyond = array_diff($data['permissions'], $grantable);
        if ($beyond !== []) {
            throw ValidationException::withMessages(['permissions' => ['You can only give a role what your own role allows.']]);
        }

        // A role always shows View for a module it can act on (expand() adds it anyway).
        $data['permissions'] = array_values(array_unique(array_merge(
            $data['permissions'],
            array_map(fn ($p) => explode('.', $p, 2)[0].'.view', $data['permissions'])
        )));

        return $data;
    }

    /** The ticks the caller may hand out: everything offered for an admin / agent / Super Admin, else their own. @return list<string> */
    private function grantable(Request $request, array $offered): array
    {
        $caller = $request->user();
        $all = [];
        foreach ($offered as $key => $m) {
            foreach (array_keys($m['actions']) as $a) {
                $all[] = "{$key}.{$a}";
            }
        }
        if ($request->attributes->get('is_super_admin') || $caller->isSuperAdmin() || $caller->hasRole('admin') || $caller->hasRole('agent')) {
            return $all;
        }
        // A client role's own ticks are exact (and a client's edited copy replaces its built-in role); only an
        // unedited built-in role (user, sales, ...) is read from its route permissions - a client role holding
        // manage-crm for "view" must not hand out "delete".
        $mine = RoleOverrides::permissionNames($caller);
        $effective = RoleOverrides::isRestricted($caller) ? $mine : array_unique([...$mine, ...PermissionMatrix::fromGrants($mine)]);

        return array_values(array_intersect($all, $effective));
    }

    /** @return list<array<string, mixed>> */
    private function modules(array $offered): array
    {
        $out = [];
        foreach ($offered as $key => $m) {
            $out[] = ['key' => $key, 'label' => $m['label'], 'group' => $m['group'], 'actions' => collect($m['actions'])->map(fn ($label, $a) => ['key' => $a, 'label' => $label])->values()];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function present(Role $role, array $offered, int $users): array
    {
        $names = $role->permissions->pluck('name')->all();
        $fine = $role->isClientRole() ? array_values(array_intersect($names, PermissionMatrix::allFine())) : PermissionMatrix::fromGrants($names);
        $fine = array_values(array_filter($fine, fn ($p) => isset($offered[explode('.', $p, 2)[0]])));

        return [
            'id' => $role->id,
            'name' => $role->name,
            'label' => $role->displayName(),
            'description' => $role->description,
            'is_custom' => $role->isClientRole(),
            'permissions' => $fine,
            'users_count' => $users,
        ];
    }
}
