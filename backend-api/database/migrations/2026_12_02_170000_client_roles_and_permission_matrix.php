<?php

use App\Support\PermissionMatrix;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * 2026-12-02 (owner request) - client roles with a View / Create / Edit / Delete matrix; access by role only.
 *
 *  1. roles.account_id (a client's own role; null = built-in), roles.label, roles.description.
 *  2. The matrix permissions ("lead_crm.view", ...), see App\Support\PermissionMatrix.
 *  3. Per-user grants end: each user who had direct permissions (the old Team → Permissions screen) gets a
 *     role of their account holding exactly what they had (their roles' permissions + the direct ones, with the
 *     matching matrix ticks), and the direct grants are removed. Nobody gains or loses access.
 *
 * Idempotent; down() drops the columns and the matrix permissions (converted roles are kept as plain roles).
 */
return new class extends Migration
{
    public function up(): void
    {
        $tables = config('permission.table_names');
        $roles = $tables['roles'] ?? 'roles';
        $permissions = $tables['permissions'] ?? 'permissions';
        $modelHasPermissions = $tables['model_has_permissions'] ?? 'model_has_permissions';
        $modelHasRoles = $tables['model_has_roles'] ?? 'model_has_roles';
        $roleHasPermissions = $tables['role_has_permissions'] ?? 'role_has_permissions';

        if (! Schema::hasColumn($roles, 'account_id')) {
            Schema::table($roles, function (Blueprint $table) {
                $table->foreignId('account_id')->nullable()->after('id')->constrained('accounts')->cascadeOnDelete();
                $table->string('label', 60)->nullable()->after('guard_name');
                $table->string('description', 255)->nullable()->after('label');
                $table->index(['account_id', 'label'], 'roles_account_label_index');
            });
        }

        $guard = 'web'; // where every permission of this app is registered
        $now = now();
        foreach (PermissionMatrix::allFine() as $name) {
            DB::table($permissions)->insertOrIgnore(['name' => $name, 'guard_name' => $guard, 'created_at' => $now, 'updated_at' => $now]);
        }
        $permissionId = DB::table($permissions)->where('guard_name', $guard)->pluck('id', 'name');
        $userModel = \App\Models\User::class;

        $direct = DB::table($modelHasPermissions)->where('model_type', $userModel)->get()->groupBy('model_id');
        foreach ($direct as $userId => $rows) {
            $user = DB::table('users')->where('id', $userId)->first(['id', 'name', 'account_id']);
            if (! $user || ! $user->account_id) {
                continue; // platform staff keep their grants (Super Admin has every permission anyway)
            }
            $roleIds = DB::table($modelHasRoles)->where('model_type', $userModel)->where('model_id', $userId)->pluck('role_id');
            $names = DB::table($permissions)
                ->whereIn('id', DB::table($roleHasPermissions)->whereIn('role_id', $roleIds)->pluck('permission_id')->merge($rows->pluck('permission_id')))
                ->pluck('name')->unique()->values()->all();
            $names = array_values(array_unique([...$names, ...PermissionMatrix::fromGrants($names)]));

            $baseLabel = DB::table($roles)->whereIn('id', $roleIds)->whereNull('account_id')->orderBy('id')->value('name') ?? 'member';
            $label = Str::limit(ucfirst(str_replace('_', ' ', $baseLabel)).' — '.$user->name, 60, '');
            $roleId = DB::table($roles)->insertGetId([
                'account_id' => $user->account_id,
                'name' => 'acct'.$user->account_id.'-r-'.Str::lower(Str::random(10)),
                'guard_name' => $guard,
                'label' => $label,
                'description' => 'Made from this person\'s own permissions when per-person permissions were replaced by roles.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            foreach ($names as $name) {
                if (isset($permissionId[$name])) {
                    DB::table($roleHasPermissions)->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId[$name]]);
                }
            }
            DB::table($modelHasRoles)->where('model_type', $userModel)->where('model_id', $userId)->delete();
            DB::table($modelHasRoles)->insert(['role_id' => $roleId, 'model_type' => $userModel, 'model_id' => $userId]);
            DB::table($modelHasPermissions)->where('model_type', $userModel)->where('model_id', $userId)->delete();
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $tables = config('permission.table_names');
        $roles = $tables['roles'] ?? 'roles';
        $permissions = $tables['permissions'] ?? 'permissions';

        DB::table($permissions)->whereIn('name', PermissionMatrix::allFine())->delete();
        if (Schema::hasColumn($roles, 'account_id')) {
            Schema::table($roles, function (Blueprint $table) {
                $table->dropIndex('roles_account_label_index');
                $table->dropConstrainedForeignId('account_id');
                $table->dropColumn(['label', 'description']);
            });
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
