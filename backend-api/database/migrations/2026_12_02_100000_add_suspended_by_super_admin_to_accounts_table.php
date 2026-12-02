<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manage Clients red-team fix (2026-12-02) — records that a client's current suspension (or other
 * non-active status) was set by the Super Admin. An Agent may still suspend and re-activate its own
 * sub-clients, but can no longer lift a status the Super Admin set (AccountController::update()).
 * Cleared automatically whenever the account becomes active again (Account::booted()).
 * Existing rows default to false: who suspended them before this column existed is unknown.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->boolean('suspended_by_super_admin')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('suspended_by_super_admin');
        });
    }
};
