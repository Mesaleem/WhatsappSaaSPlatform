<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Starter trimmed (owner request 2026-10-17): no Facebook & Instagram (the `social`
 * capability), one user -- the hidden website trial, which mirrors Starter, too. The keyword chatbot leaves Starter in code (PlanModules: the
 * chatbot module now comes with journey_automation, not whatsapp_send).
 *
 * New purchases get this at once. A running Starter term keeps the user limit it was bought
 * with (plan terms are captured on the invoice); `php artisan entitlements:reconcile-plan
 * starter` removes Facebook & Instagram from current Starter clients now, otherwise it goes at
 * their next payment.
 *
 * The website's Starter card is fixed too when the Super Admin has saved the pricing content
 * (a saved copy overrides SiteContentDefaults).
 */
return new class extends Migration
{
    private const REMOVED_LINES = [
        'Keyword chatbot rules — automatic replies 24×7',
        'Facebook & Instagram — connect Pages, publish posts, social inbox',
    ];

    private const OLD_TEAM_LINE = 'Team users with roles';

    private const NEW_TEAM_LINE = '1 user login';

    public function up(): void
    {
        $now = now();
        $planId = DB::table('plans')->where('slug', 'starter')->value('id');
        $socialId = DB::table('capabilities')->where('slug', 'social')->value('id');

        // The hidden website trial gives Starter's features, so it loses Facebook & Instagram too.
        $trialId = DB::table('plans')->where('slug', 'trial')->value('id');
        if ($trialId !== null) {
            if ($socialId !== null) {
                DB::table('plan_entitlements')->where('plan_id', $trialId)->where('capability_id', $socialId)->delete();
            }
            DB::table('plans')->where('id', $trialId)->update(['max_users' => 1, 'updated_at' => $now]);
        }

        if ($planId !== null) {
            if ($socialId !== null) {
                DB::table('plan_entitlements')->where('plan_id', $planId)->where('capability_id', $socialId)->delete();
            }
            DB::table('plans')->where('id', $planId)->update(['max_users' => 1, 'updated_at' => $now]);
        }

        $this->rewriteSavedStarterCard(function (array $lines): array {
            $lines = array_values(array_filter($lines, fn ($line) => ! in_array($line, self::REMOVED_LINES, true)));

            return array_map(fn ($line) => $line === self::OLD_TEAM_LINE ? self::NEW_TEAM_LINE : $line, $lines);
        });
    }

    public function down(): void
    {
        $now = now();
        $planId = DB::table('plans')->where('slug', 'starter')->value('id');
        $socialId = DB::table('capabilities')->where('slug', 'social')->value('id');

        if ($planId !== null) {
            if ($socialId !== null && ! DB::table('plan_entitlements')->where('plan_id', $planId)->where('capability_id', $socialId)->exists()) {
                DB::table('plan_entitlements')->insert(['plan_id' => $planId, 'capability_id' => $socialId, 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('plans')->where('id', $planId)->update(['max_users' => 2, 'updated_at' => $now]);
        }

        $trialId = DB::table('plans')->where('slug', 'trial')->value('id');
        if ($trialId !== null) {
            if ($socialId !== null && ! DB::table('plan_entitlements')->where('plan_id', $trialId)->where('capability_id', $socialId)->exists()) {
                DB::table('plan_entitlements')->insert(['plan_id' => $trialId, 'capability_id' => $socialId, 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('plans')->where('id', $trialId)->update(['max_users' => 2, 'updated_at' => $now]);
        }

        $this->rewriteSavedStarterCard(fn (array $lines): array => array_map(fn ($line) => $line === self::NEW_TEAM_LINE ? self::OLD_TEAM_LINE : $line, $lines));
    }

    /** Applies $change to the Starter feature lines of a SAVED pricing page, if there is one. */
    private function rewriteSavedStarterCard(callable $change): void
    {
        $row = DB::table('site_contents')->where('key', 'pricing')->first();
        if ($row === null) {
            return;
        }

        $value = json_decode((string) $row->value, true);
        if (! is_array($value) || ! is_array($value['plan_features'] ?? null)) {
            return;
        }

        foreach ($value['plan_features'] as $i => $entry) {
            if (($entry['plan'] ?? null) === 'starter' && is_array($entry['features'] ?? null)) {
                $value['plan_features'][$i]['features'] = $change($entry['features']);
            }
        }

        DB::table('site_contents')->where('key', 'pricing')->update(['value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        Cache::forget('public_site:content:v1');
    }
};
