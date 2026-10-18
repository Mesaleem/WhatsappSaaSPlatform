<?php

namespace App\Services\Access;

/**
 * Which menu modules a set of capabilities opens (plan restructure,
 * 2026-10-15). A client on a plan (Account::$modules_from_plan) gets exactly
 * these modules — the plan decides, there is no per-client module checklist
 * any more. The Create Client form shows the same list for the chosen plan.
 *
 * The paid Custom Contact Groups add-on is a free baseline module
 * (Account::withFreeBaselineModules) and Super-Admin-only Device Settings is
 * never opened by a plan.
 */
final class PlanModules
{
    /** Every client has these, whatever the plan. */
    public const BASE = ['dashboard', 'analytics', 'billing', 'team_management', 'notifications'];

    /**
     * capability slug => modules it opens. The chatbot module (keyword rules and journeys) comes
     * with automation, not with sending (owner request 2026-10-17: Starter has no chatbot).
     */
    public const BY_CAPABILITY = [
        'whatsapp_send' => ['whatsapp_setup', 'send_alert', 'templates', 'message_logs'],
        'journey_automation' => ['chatbot'],
        'crm' => ['lead_crm'],
        'social' => ['social_accounts', 'social_inbox', 'comment_automation', 'reports'],
        // Ads need the connected ad account (Social Accounts) and capture leads into the CRM.
        'ads' => ['meta_ads', 'social_accounts', 'lead_crm'],
        'external_api' => ['developer_api'],
    ];

    /** The capability that (first) opens $module — for "your plan lacks X" refusals and audit rows. */
    public static function capabilityFor(string $module): ?string
    {
        if ($module === 'industry_modules') {
            return null;
        }
        foreach (self::BY_CAPABILITY as $capability => $modules) {
            if (in_array($module, $modules, true)) {
                return $capability;
            }
        }

        return null;
    }

    /**
     * @param  iterable<string>  $capabilitySlugs
     * @return list<string>
     */
    /**
     * The menu modules a plan gives, with the plan rules on top of the capability map (2026-10-17/18):
     * Contact Groups come with sending or native groups (not with CRM alone); a plan with a WhatsApp
     * engine gets its setup page; a single-user plan has no team to manage. Used for a client's real
     * menu (Account::planModules) AND the Create Client preview, so the two always agree.
     *
     * @param  iterable<string>  $capabilitySlugs
     * @return list<string>
     */
    public static function forPlanTerms(iterable $capabilitySlugs, ?string $engineType, ?int $userLimit): array
    {
        $slugs = is_array($capabilitySlugs) ? $capabilitySlugs : iterator_to_array($capabilitySlugs, false);
        $modules = self::forCapabilities($slugs);

        if (array_intersect($slugs, ['whatsapp_send', 'whatsapp_groups']) !== []) {
            $modules[] = 'contact_groups';
        }
        if (in_array($engineType, ['qr', 'meta'], true)) {
            $modules[] = 'whatsapp_setup';
        }
        $modules = array_values(array_unique($modules));
        if ($userLimit === 1) {
            $modules = array_values(array_diff($modules, ['team_management']));
        }

        return $modules;
    }

    /** The Dashboard widget set (Account::$module_assignment) that fits a plan's capabilities. */
    public static function assignmentFor(iterable $capabilitySlugs, ?string $engineType): string
    {
        $slugs = is_array($capabilitySlugs) ? $capabilitySlugs : iterator_to_array($capabilitySlugs, false);
        $social = array_intersect($slugs, ['social', 'ads']) !== [];
        $whatsapp = in_array($engineType, ['qr', 'meta'], true);

        return $social && $whatsapp ? 'both' : ($social ? 'social_media' : 'whatsapp_messaging');
    }

    public static function forCapabilities(iterable $capabilitySlugs): array
    {
        $modules = self::BASE;
        foreach ($capabilitySlugs as $slug) {
            $modules = array_merge($modules, self::BY_CAPABILITY[$slug] ?? []);
            // Any industry capability (industry_education, ...) opens the Industry Modules area.
            if (str_starts_with($slug, 'industry_')) {
                $modules[] = 'industry_modules';
            }
        }

        return array_values(array_unique($modules));
    }
}
