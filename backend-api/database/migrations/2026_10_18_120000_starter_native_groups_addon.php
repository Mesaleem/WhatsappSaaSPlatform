<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Native WhatsApp groups are a paid add-on on Starter (owner request 2026-10-18), as on the CRM
 * plan: Starter (and the hidden website trial, which mirrors it) no longer bundles the
 * `whatsapp_groups` capability; a client buys "Native WhatsApp Groups" on the Add-ons page.
 * Contact groups (a broadcast list -- each member gets their own message) stay free with sending.
 *
 * New purchases get this at once; current Starter clients keep native groups until their next
 * payment (or `php artisan entitlements:reconcile-plan starter`). The website's Starter card is
 * fixed too when the Super Admin has saved the pricing content.
 */
return new class extends Migration
{
    private const OLD_LINE = 'Send to WhatsApp groups';

    private const NEW_LINE = 'Native WhatsApp groups (add-on)';

    public function up(): void
    {
        $capabilityId = DB::table('capabilities')->where('slug', 'whatsapp_groups')->value('id');
        if ($capabilityId !== null) {
            $planIds = DB::table('plans')->whereIn('slug', ['starter', 'trial'])->pluck('id');
            DB::table('plan_entitlements')->whereIn('plan_id', $planIds)->where('capability_id', $capabilityId)->delete();
        }

        $this->rewriteSavedStarterCard(self::OLD_LINE, self::NEW_LINE);
    }

    public function down(): void
    {
        $capabilityId = DB::table('capabilities')->where('slug', 'whatsapp_groups')->value('id');
        if ($capabilityId !== null) {
            $now = now();
            foreach (DB::table('plans')->whereIn('slug', ['starter', 'trial'])->pluck('id') as $planId) {
                if (! DB::table('plan_entitlements')->where('plan_id', $planId)->where('capability_id', $capabilityId)->exists()) {
                    DB::table('plan_entitlements')->insert(['plan_id' => $planId, 'capability_id' => $capabilityId, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }

        $this->rewriteSavedStarterCard(self::NEW_LINE, self::OLD_LINE);
    }

    /** Replaces one Starter feature line of a SAVED pricing page, if there is one. */
    private function rewriteSavedStarterCard(string $from, string $to): void
    {
        $row = DB::table('site_contents')->where('key', 'pricing')->first();
        if ($row !== null) {
            $value = json_decode((string) $row->value, true);
            if (is_array($value) && is_array($value['plan_features'] ?? null)) {
                foreach ($value['plan_features'] as $i => $entry) {
                    if (($entry['plan'] ?? null) === 'starter' && is_array($entry['features'] ?? null)) {
                        $value['plan_features'][$i]['features'] = array_map(fn ($line) => $line === $from ? $to : $line, $entry['features']);
                    }
                }
                DB::table('site_contents')->where('key', 'pricing')->update(['value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            }
        }

        Cache::forget('public_site:content:v1');
        Cache::forget('public_site:plans:v1');
    }
};
