<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Three plans on sale + Custom (owner decision 2026-12-02).
 *
 * On sale (public): Starter (WhatsApp on QR), Ads + CRM (`meta_ads_crm`, QR) and Education.
 * Hidden: Growth, Business, CRM, Meta Growth, Meta Pro. Hidden plans stay ACTIVE, so a client
 * already on one keeps it and can renew, and the Super Admin / agents can still give one from
 * Create / Edit Client. The Meta WhatsApp plans are hidden because the platform has no Meta
 * business verification yet (no GST). Re-show any plan with "Public" in Super Admin → Plans.
 *
 * Also switches on the qr/ads provider row: lead-form ads use the connected Facebook Page / ad
 * account, not the WhatsApp engine, so an Ads + CRM client on QR gets its `ads` entitlement.
 * Accounts already on a plan pick it up at their next payment or entitlement reconcile.
 */
return new class extends Migration
{
    private const SHOW = ['starter', 'meta_ads_crm', 'education'];

    private const HIDE = ['growth', 'business', 'crm', 'meta_growth', 'meta_pro'];

    public function up(): void
    {
        $this->setPublic(self::SHOW, true);
        $this->setPublic(self::HIDE, false);
        $this->setQrAds(true, 'Lead-form ads need a connected Facebook Page / ad account, not a WhatsApp engine. Click-to-WhatsApp ads still need a Meta number.');
        $this->fixAdsPlan();
    }

    /**
     * A database that ran an earlier draft of `2026_12_02_110000` has the Ads plan on the Meta engine
     * without `social` (needed to connect the Facebook Page). Put it on QR with ads + crm + social and
     * the "Ads + CRM" label. Idempotent; nothing when the plan does not exist.
     */
    private function fixAdsPlan(): void
    {
        if (! Schema::hasTable('plans') || ! Schema::hasTable('plan_entitlements')) {
            return;
        }
        $plan = DB::table('plans')->where('slug', 'meta_ads_crm')->whereNull('account_id')->first();
        if (! $plan) {
            return;
        }
        $now = now();
        DB::table('plans')->where('id', $plan->id)->update(['engine_type' => 'qr', 'label' => 'Ads + CRM', 'updated_at' => $now]);
        foreach (DB::table('capabilities')->whereIn('slug', ['ads', 'crm', 'social'])->pluck('id') as $capabilityId) {
            $exists = DB::table('plan_entitlements')->where('plan_id', $plan->id)->where('capability_id', $capabilityId)->exists();
            if (! $exists) {
                DB::table('plan_entitlements')->insert([
                    'plan_id' => $plan->id, 'capability_id' => $capabilityId, 'usage_limit' => null,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Back to the line-up before this change. Growth and Business are left as they are:
        // their earlier visibility differed per installation.
        $this->setPublic(['crm', 'meta_growth', 'meta_pro'], true);
        $this->setPublic(['education'], false);
        $this->setQrAds(false, 'Business/product-tier restriction: QR does not get Ads; CTWA ad-lead capture is also Meta-webhook-specific.');
    }

    /** @param array<int, string> $slugs */
    private function setPublic(array $slugs, bool $public): void
    {
        if (! Schema::hasTable('plans') || ! Schema::hasColumn('plans', 'is_public')) {
            return;
        }

        DB::table('plans')->whereIn('slug', $slugs)->whereNull('account_id')
            ->update(['is_public' => $public, 'updated_at' => now()]);
    }

    private function setQrAds(bool $supported, string $reason): void
    {
        if (! Schema::hasTable('provider_capabilities')) {
            return;
        }

        $providerId = DB::table('providers')->where('slug', 'qr')->value('id');
        $capabilityId = DB::table('capabilities')->where('slug', 'ads')->value('id');
        if ($providerId === null || $capabilityId === null) {
            return; // a fresh database: the foundation seeder writes the row
        }

        $now = now();
        $exists = DB::table('provider_capabilities')->where('provider_id', $providerId)->where('capability_id', $capabilityId)->exists();
        if ($exists) {
            DB::table('provider_capabilities')->where('provider_id', $providerId)->where('capability_id', $capabilityId)
                ->update(['supported' => $supported, 'reason' => $reason, 'updated_at' => $now]);
        } else {
            DB::table('provider_capabilities')->insert([
                'provider_id' => $providerId, 'capability_id' => $capabilityId, 'supported' => $supported,
                'reason' => $reason, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        Cache::forget('provider_capability:qr:ads');
    }
};
