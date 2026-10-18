<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Meta plans: unlimited templates (owner decision 2026-10-18). Every template message is paid per
 * message from the message wallet, so capping how many templates a client may create (10 / 30)
 * only got in the way. The plans and the running Meta Growth / Meta Pro subscriptions (the limit
 * is copied onto the subscription at payment) become unlimited; custom plans keep their own limit.
 */
return new class extends Migration
{
    private const PLANS = ['meta_growth' => 10, 'meta_pro' => 30];

    public function up(): void
    {
        DB::table('plans')->whereIn('slug', array_keys(self::PLANS))->update(['max_meta_templates' => null, 'updated_at' => now()]);

        foreach (array_keys(self::PLANS) as $slug) {
            DB::table('subscriptions')
                ->whereIn('account_id', $this->accountsOn($slug))
                ->where('engine_type', 'meta')
                ->update(['max_meta_templates' => null, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (self::PLANS as $slug => $limit) {
            DB::table('plans')->where('slug', $slug)->update(['max_meta_templates' => $limit, 'updated_at' => now()]);
        }
    }

    /** Accounts whose latest paid plan invoice is $slug. */
    private function accountsOn(string $slug): array
    {
        return DB::table('invoices as i')
            ->where('i.plan_key', $slug)
            ->where('i.status', 'paid')
            ->whereNotExists(fn ($q) => $q->from('invoices as later')
                ->whereColumn('later.account_id', 'i.account_id')
                ->where('later.status', 'paid')
                ->whereIn('later.plan_key', DB::table('plans')->select('slug'))
                ->whereColumn('later.paid_at', '>', 'i.paid_at'))
            ->pluck('i.account_id')->unique()->values()->all();
    }
};
