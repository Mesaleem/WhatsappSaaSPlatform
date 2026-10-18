<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * CRM plan with WhatsApp (owner request 2026-10-17): ₹999, the QR (Baileys) engine,
 * unlimited messages — WhatsApp only to send from the CRM (quotations, invoices, receipts)
 * and connect the number in WhatsApp Setup. No Send Notification, templates, bulk or inbox
 * (the plan has no whatsapp_send capability). Native WhatsApp groups are a paid add-on, as
 * for any plan that does not bundle them.
 *
 * New purchases get this at once. A running CRM term keeps the engine it was bought with
 * (plan terms are captured on the invoice) until it is renewed.
 *
 * The website's CRM card gets its own feature lines (in SiteContentDefaults, and in a saved
 * pricing page if the Super Admin has saved one).
 */
return new class extends Migration
{
    public const CRM_FEATURES = [
        'CRM: leads, contacts, pipeline, deals, companies and tasks',
        'Quotations, invoices and payment receipts',
        '1 WhatsApp number — connect by QR scan',
        'Send quotations, invoices and receipts on WhatsApp — unlimited',
        'Native WhatsApp groups (add-on)',
        '3 team users',
        'Developer API key',
    ];

    public function up(): void
    {
        DB::table('plans')->where('slug', 'crm')->update([
            'price' => 999.00,
            'engine_type' => 'qr',
            'billing_model' => 'unlimited',
            'total_allocated_messages' => null,
            'description' => 'CRM with WhatsApp: leads, contacts, pipeline, deals, companies and tasks; send quotations, invoices and receipts on WhatsApp (QR).',
            'updated_at' => now(),
        ]);

        $this->setSavedCrmCard(self::CRM_FEATURES);
    }

    public function down(): void
    {
        DB::table('plans')->where('slug', 'crm')->update([
            'price' => 899.00,
            'engine_type' => 'none',
            'description' => 'CRM only: leads, contacts, pipeline, deals, companies and tasks. No WhatsApp sending.',
            'updated_at' => now(),
        ]);

        $this->setSavedCrmCard(null);
    }

    /** Sets (or with null removes) the CRM lines of a SAVED pricing page, if there is one. */
    private function setSavedCrmCard(?array $features): void
    {
        $row = DB::table('site_contents')->where('key', 'pricing')->first();
        if ($row === null) {
            return;
        }

        $value = json_decode((string) $row->value, true);
        if (! is_array($value)) {
            return;
        }

        $entries = array_values(array_filter(
            is_array($value['plan_features'] ?? null) ? $value['plan_features'] : [],
            fn ($entry) => ($entry['plan'] ?? null) !== 'crm',
        ));
        if ($features !== null) {
            $entries[] = ['plan' => 'crm', 'features' => $features];
        }
        $value['plan_features'] = $entries;

        DB::table('site_contents')->where('key', 'pricing')->update(['value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        Cache::forget('public_site:content:v1');
    }
};
