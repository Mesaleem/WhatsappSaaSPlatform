<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-02 elephant test: MySQL indexes a foreign key's columns on its own, so crm_leads (contact_id, account_id)
 * is indexed there (the composite FK's index - see 2026_09_22_190002). SQLite does not, so on the test database
 * each contact's lead count scanned every lead and a 20,000-contact export took 44 s instead of 2 s. This adds the
 * same index on SQLite only; on MySQL it would duplicate the FK's own index, so nothing runs there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite' || ! Schema::hasTable('crm_leads')) {
            return;
        }
        Schema::table('crm_leads', fn (Blueprint $t) => $t->index(['contact_id', 'account_id'], 'crm_leads_contact_account_sqlite_index'));
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite' || ! Schema::hasTable('crm_leads')) {
            return;
        }
        Schema::table('crm_leads', fn (Blueprint $t) => $t->dropIndex('crm_leads_contact_account_sqlite_index'));
    }
};
