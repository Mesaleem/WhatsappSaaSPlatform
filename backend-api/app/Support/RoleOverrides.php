<?php

namespace App\Support;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * 2026-12-02 (owner request "need edit permission for admin") - a client's own edit of a built-in role.
 *
 * Built-in roles (admin, user, sales, social_marketer) are shared by every client, so a client's edit is a role of
 * that client with `base_role` set. Everyone in the client who holds the built-in role also holds the edited copy
 * (kept in step by sync()); for that person the copy's ticks REPLACE the built-in role's:
 *  - EnforceRoleActions checks each module call against effectiveRoles() (the covered built-in role is left out);
 *  - permissionNames() is what the app shows (menus), without the covered built-in role's module grants.
 * The person keeps the built-in role itself, so "is this an admin" checks (owner protection, tenant scope) are
 * unchanged.
 */
final class RoleOverrides
{
    /** The built-in roles a client may edit for its own team. */
    public const EDITABLE = ['admin', 'user', 'sales', 'social_marketer'];

    public static function nameFor(int $accountId, string $base): string
    {
        return Role::CLIENT_PREFIX.$accountId.'-b-'.$base;
    }

    /** Does this client have any edited built-in role? Cached: asked on every request (EnforceRoleActions). */
    public static function accountHasAny(int $accountId): bool
    {
        return (bool) \Illuminate\Support\Facades\Cache::rememberForever("role-overrides:{$accountId}", fn () => self::forAccount($accountId)->isNotEmpty() ? 1 : 0);
    }

    /** Call after an edited copy is saved or removed. */
    public static function forget(int $accountId): void
    {
        \Illuminate\Support\Facades\Cache::forget("role-overrides:{$accountId}");
    }

    /** The client's edited copies, keyed by built-in name. @return Collection<string, Role> */
    public static function forAccount(int $accountId): Collection
    {
        return Role::ofAccount($accountId)->whereNotNull('base_role')->get()->keyBy('base_role');
    }

    /** Gives this person exactly the edited copies matching their built-in roles. Returns true when it changed anything. */
    public static function sync(User $user): bool
    {
        if ($user->account_id === null) {
            return false;
        }
        $overrides = self::forAccount((int) $user->account_id);
        $held = $user->roles()->get();
        $builtIn = $held->whereNull('account_id')->pluck('name')->all();
        $want = $overrides->filter(fn (Role $r, string $base) => in_array($base, $builtIn, true))->pluck('id')->all();
        $have = $held->whereNotNull('base_role')->pluck('id')->all();

        $add = array_values(array_diff($want, $have));
        $remove = array_values(array_diff($have, $want));
        if ($add === [] && $remove === []) {
            $user->setRelation('roles', $held); // fresh: an already-loaded relation may predate the edit

            return false;
        }
        $table = config('permission.table_names.model_has_roles', 'model_has_roles');
        if ($remove !== []) {
            DB::table($table)->where('model_type', User::class)->where('model_id', $user->id)->whereIn('role_id', $remove)->delete();
        }
        foreach ($add as $roleId) {
            DB::table($table)->insertOrIgnore(['role_id' => $roleId, 'model_type' => User::class, 'model_id' => $user->id]);
        }
        $user->setRelation('roles', $user->roles()->get());
        $user->unsetRelation('permissions');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return true;
    }

    public static function syncAccount(int $accountId): void
    {
        User::where('account_id', $accountId)->orderBy('id')->each(fn (User $u) => self::sync($u));
    }

    /** The roles whose ticks count for this person: a built-in role covered by the client's edited copy is left out. */
    public static function effectiveRoles(User $user): Collection
    {
        $roles = $user->roles;
        $covered = $roles->whereNotNull('base_role')->pluck('base_role')->all();

        return $roles->reject(fn ($r) => $r->account_id === null && in_array($r->name, $covered, true))->values();
    }

    /** True when every role that counts is the client's own (custom or edited copy): each module action is then checked. */
    public static function isRestricted(User $user): bool
    {
        $effective = self::effectiveRoles($user);

        return $effective->isNotEmpty() && $effective->every(fn ($r) => $r->account_id !== null);
    }

    /** Does this person's role allow this matrix action ("lead_crm.delete")? Only for a restricted person. */
    public static function allows(User $user, string $fine): bool
    {
        return self::effectiveRoles($user)->contains(fn ($r) => $r->permissions->contains('name', $fine));
    }

    /**
     * The permission names the app shows this person (menus, buttons): their permissions, minus the module grants
     * that only a covered built-in role gave them.
     *
     * @return list<string>
     */
    public static function permissionNames(User $user): array
    {
        $all = $user->getAllPermissions()->pluck('name')->all();
        $roles = $user->roles;
        if ($roles->whereNotNull('base_role')->isEmpty()) {
            return $all;
        }
        $effective = self::effectiveRoles($user)->load('permissions:id,name');
        $kept = $effective->flatMap(fn ($r) => $r->permissions->pluck('name'))->unique()->all();
        $kept = [...$kept, ...$user->getDirectPermissions()->pluck('name')->all()];
        $moduleGrants = collect(PermissionMatrix::MODULES)->flatMap(fn ($m) => collect($m['grants'])->flatten())->unique()->all();
        $moduleGrants = [...$moduleGrants, ...PermissionMatrix::allFine()];

        return array_values(array_filter($all, fn ($p) => in_array($p, $kept, true) || ! in_array($p, $moduleGrants, true)));
    }
}
