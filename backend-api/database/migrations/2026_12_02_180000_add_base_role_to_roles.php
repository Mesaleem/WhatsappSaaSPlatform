<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-02 (owner request "need edit permission for admin") - a client can edit the built-in roles (Admin, User,
 * Sales, Social marketer) for its own team. The edit is stored as a role of that client with `base_role` = the
 * built-in role's name; everyone in that client holding the built-in role also holds this copy, and its ticks
 * replace the built-in role's (see App\Support\RoleOverrides). Other clients are unaffected.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roles = config('permission.table_names.roles', 'roles');
        if (! Schema::hasColumn($roles, 'base_role')) {
            Schema::table($roles, function (Blueprint $table) {
                $table->string('base_role', 64)->nullable()->after('description');
                $table->index(['account_id', 'base_role'], 'roles_account_base_role_index');
            });
        }
    }

    public function down(): void
    {
        $roles = config('permission.table_names.roles', 'roles');
        if (Schema::hasColumn($roles, 'base_role')) {
            Schema::table($roles, function (Blueprint $table) {
                $table->dropIndex('roles_account_base_role_index');
                $table->dropColumn('base_role');
            });
        }
    }
};
