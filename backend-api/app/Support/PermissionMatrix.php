<?php

namespace App\Support;

/**
 * 2026-12-02 (owner request) - client roles: each client creates its own roles and ticks, per module, what the
 * role may do (View / Create / Edit / Delete). Access is by role only (no per-user grants).
 *
 * A module here is one area of the app. For each module:
 *   - `plan_module`  the account module (Account::MODULES) the client's plan must include for it to be offered;
 *   - `prefixes`     the API paths (after /api/) the module owns: EnforceRoleActions maps a request to a module by
 *                    the longest matching prefix, and its HTTP method to an action;
 *   - `actions`      the actions offered for it, with the wording the owner sees;
 *   - `grants`       the existing route permissions (the `permission:` middleware on those routes) a role needs
 *                    to reach the module at all: `view` for any action, plus one entry per write action.
 *
 * A role's own permission set = the fine names ("lead_crm.view", ...) + the grants they imply, so every existing
 * `permission:` route check keeps working unchanged; EnforceRoleActions then narrows each request to the exact
 * action the role has. Every prefix that a granted permission opens is listed under some module, so a client role
 * never reaches a route through a grant without its action being checked.
 */
final class PermissionMatrix
{
    public const ACTIONS = ['view', 'create', 'update', 'delete'];

    public const MODULES = [
        'send_alert' => [
            'label' => 'Send messages & WhatsApp inbox',
            'group' => 'WhatsApp',
            'plan_module' => 'send_alert',
            'prefixes' => ['alerts', 'whatsapp/inbox'],
            'actions' => ['view' => 'View', 'create' => 'Send / reply'],
            'grants' => ['view' => ['send-messages']],
        ],
        'contact_groups' => [
            'label' => 'Contact groups',
            'group' => 'WhatsApp',
            'plan_module' => 'contact_groups',
            'prefixes' => ['groups'],
            'actions' => ['view' => 'View', 'create' => 'Create / import / send', 'update' => 'Edit', 'delete' => 'Delete'],
            'grants' => ['view' => ['send-messages']],
        ],
        'message_logs' => [
            'label' => 'Message logs',
            'group' => 'WhatsApp',
            'plan_module' => 'message_logs',
            'prefixes' => ['message-logs', 'alerts/logs', 'exports'],
            'actions' => ['view' => 'View / export', 'create' => 'Resend'],
            'grants' => ['view' => ['view-logs'], 'create' => ['send-messages']],
        ],
        'analytics' => [
            'label' => 'Analytics',
            'group' => 'WhatsApp',
            'plan_module' => 'analytics',
            'prefixes' => ['analytics'],
            'actions' => ['view' => 'View'],
            'grants' => ['view' => ['view-analytics']],
        ],
        'chatbot' => [
            'label' => 'Chatbot & journeys',
            'group' => 'WhatsApp',
            'plan_module' => 'chatbot',
            'prefixes' => ['chatbot', 'whatsapp/flows', 'whatsapp/api-connections', 'whatsapp/global-variables', 'whatsapp/meta-flows', 'ai-agents', 'knowledge-bases'],
            'actions' => ['view' => 'View', 'create' => 'Create', 'update' => 'Edit', 'delete' => 'Delete'],
            'grants' => ['view' => ['manage-chatbot', 'whatsapp.view'], 'create' => ['whatsapp.create'], 'update' => ['whatsapp.edit'], 'delete' => ['whatsapp.delete']],
        ],
        'whatsapp_setup' => [
            'label' => 'WhatsApp connection',
            'group' => 'WhatsApp',
            'plan_module' => 'whatsapp_setup',
            'prefixes' => ['whatsapp/logout', 'whatsapp/meta-config', 'whatsapp/numbers', 'whatsapp/start-session'],
            'actions' => ['view' => 'View', 'update' => 'Connect / change'],
            'grants' => ['view' => ['manage-whatsapp-setup']],
        ],
        'developer_api' => [
            'label' => 'Developer API',
            'group' => 'WhatsApp',
            'plan_module' => 'developer_api',
            'prefixes' => ['developer', 'account/api-key'],
            'actions' => ['view' => 'View', 'create' => 'Create keys / webhooks', 'update' => 'Edit', 'delete' => 'Delete'],
            'grants' => ['view' => ['manage-developer-settings']],
        ],
        'lead_crm' => [
            'label' => 'CRM — leads, contacts, deals, tasks',
            'group' => 'CRM',
            'plan_module' => 'lead_crm',
            'prefixes' => ['crm'],
            'actions' => ['view' => 'View / export', 'create' => 'Create / import', 'update' => 'Edit', 'delete' => 'Delete'],
            'grants' => ['view' => ['manage-crm']],
        ],
        'crm_sales' => [
            'label' => 'CRM — quotes, invoices & payments',
            'group' => 'CRM',
            'plan_module' => 'lead_crm',
            'prefixes' => ['crm/documents', 'crm/payments', 'crm/products', 'crm/reminders', 'crm/reports', 'crm/settings'],
            'actions' => ['view' => 'View / export', 'create' => 'Create', 'update' => 'Edit', 'delete' => 'Delete'],
            'grants' => ['view' => ['manage-crm', 'manage-crm-documents', 'manage-crm-payments']],
        ],
        'crm_all_records' => [
            'label' => 'CRM — see every team member\'s records',
            'group' => 'CRM',
            'plan_module' => 'lead_crm',
            'prefixes' => [],
            'actions' => ['view' => 'Allow'],
            'grants' => ['view' => ['view-all-crm']],
        ],
        'meta_ads' => [
            'label' => 'Meta Ads',
            'group' => 'Social & Ads',
            'plan_module' => 'meta_ads',
            'prefixes' => ['social/ads', 'social/ai'],
            'actions' => ['view' => 'View', 'create' => 'Launch', 'update' => 'Edit budget', 'delete' => 'Delete'],
            // Every ads route accepts launch-meta-ads OR its social_ads.* permission, so launch-meta-ads opens the
            // module and EnforceRoleActions narrows it to the ticked actions (built-in Admin holds it: all ticked).
            'grants' => ['view' => ['launch-meta-ads']],
        ],
        'social_accounts' => [
            'label' => 'Social accounts & posts',
            'group' => 'Social & Ads',
            'plan_module' => 'social_accounts',
            'prefixes' => ['social/accounts', 'social/oauth', 'social/organic-posts', 'social/providers', 'social/media'],
            'actions' => ['view' => 'View', 'create' => 'Connect / post', 'update' => 'Edit', 'delete' => 'Delete'],
            'grants' => ['view' => ['manage-social-accounts']],
        ],
        'social_inbox' => [
            'label' => 'Social inbox & leads',
            'group' => 'Social & Ads',
            'plan_module' => 'social_inbox',
            'prefixes' => ['social/inbox', 'social/leads'],
            'actions' => ['view' => 'View / export', 'create' => 'Reply', 'update' => 'Edit', 'delete' => 'Delete'],
            'grants' => ['view' => ['manage-social-leads']],
        ],
        'comment_automation' => [
            'label' => 'Comment automation',
            'group' => 'Social & Ads',
            'plan_module' => 'comment_automation',
            'prefixes' => ['social/comment-rules'],
            'actions' => ['view' => 'View', 'create' => 'Create', 'update' => 'Edit', 'delete' => 'Delete'],
            'grants' => ['view' => ['manage-comment-automation']],
        ],
        'reports' => [
            'label' => 'Social reports',
            'group' => 'Social & Ads',
            'plan_module' => 'reports',
            'prefixes' => ['social/reports', 'social/analytics'],
            'actions' => ['view' => 'View'],
            'grants' => ['view' => ['view-social-analytics']],
        ],
        'education' => [
            'label' => 'Education — students, attendance, fees, tests',
            'group' => 'Education',
            'plan_module' => 'industry_modules',
            'prefixes' => ['industry'],
            'actions' => ['view' => 'View / export', 'create' => 'Add / import / send', 'update' => 'Edit / mark', 'delete' => 'Delete'],
            'grants' => ['view' => ['view-industry-modules', 'view-education'], 'create' => ['manage-education'], 'update' => ['manage-education'], 'delete' => ['manage-education']],
        ],
        'team' => [
            'label' => 'Team users & roles',
            'group' => 'Account',
            'plan_module' => 'team_management',
            'prefixes' => ['team'],
            'actions' => ['view' => 'View', 'create' => 'Add', 'update' => 'Edit', 'delete' => 'Remove'],
            'grants' => ['view' => ['manage-team']],
        ],
        'billing' => [
            'label' => 'Billing & plan',
            'group' => 'Account',
            'plan_module' => 'billing',
            'prefixes' => ['billing', 'module-addons', 'quota-requests', 'whatsapp/addon-invoices'],
            'actions' => ['view' => 'View', 'create' => 'Buy / pay'],
            'grants' => ['view' => ['manage-subscriptions']],
        ],
        'audit_logs' => [
            'label' => 'Login history',
            'group' => 'Account',
            'plan_module' => null,
            'prefixes' => ['audit-logs'],
            'actions' => ['view' => 'View / export'],
            'grants' => ['view' => ['view-audit-logs']],
        ],
    ];

    /** Every fine permission name, e.g. "lead_crm.view". @return list<string> */
    public static function allFine(): array
    {
        $names = [];
        foreach (self::MODULES as $key => $m) {
            foreach (array_keys($m['actions']) as $action) {
                $names[] = "{$key}.{$action}";
            }
        }

        return $names;
    }

    /**
     * The permission set a role gets for a set of fine names: the fine names plus the route permissions they imply.
     *
     * @param list<string> $fine
     * @return list<string>
     */
    public static function expand(array $fine): array
    {
        $out = [];
        foreach ($fine as $name) {
            [$module, $action] = array_pad(explode('.', $name, 2), 2, null);
            $m = self::MODULES[$module] ?? null;
            if ($m === null || ! isset($m['actions'][$action])) {
                continue;
            }
            $out[] = $name;
            // Any action needs the module's view grants (the routes sit behind them), and "X.create" without
            // "X.view" makes no sense in the UI, so view is implied.
            foreach ($m['grants']['view'] ?? [] as $p) {
                $out[] = $p;
            }
            $out[] = "{$module}.view";
            foreach ($m['grants'][$action] ?? [] as $p) {
                $out[] = $p;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * The matrix a role with these route permissions effectively has (built-in roles, and roles converted from the
     * old per-user grants): a module is ticked for every action whose grants the role holds.
     *
     * @param list<string> $permissions
     * @return list<string>
     */
    public static function fromGrants(array $permissions): array
    {
        $have = array_flip($permissions);
        $fine = [];
        foreach (self::MODULES as $key => $m) {
            $view = $m['grants']['view'] ?? [];
            if ($view === [] || array_diff($view, $permissions) !== []) {
                continue;
            }
            foreach (array_keys($m['actions']) as $action) {
                if (isset($have["{$key}.{$action}"]) || array_diff($m['grants'][$action] ?? [], $permissions) === []) {
                    $fine[] = "{$key}.{$action}";
                }
            }
        }

        return $fine;
    }

    /** The module a request path (without the leading "api/") belongs to, by the longest prefix. */
    public static function moduleForPath(string $path): ?string
    {
        $path = trim($path, '/');
        $best = null;
        $bestLen = -1;
        foreach (self::MODULES as $key => $m) {
            foreach ($m['prefixes'] as $prefix) {
                if (($path === $prefix || str_starts_with($path, $prefix.'/')) && strlen($prefix) > $bestLen) {
                    $best = $key;
                    $bestLen = strlen($prefix);
                }
            }
        }

        return $best;
    }

    public static function actionForMethod(string $method): string
    {
        return match (strtoupper($method)) {
            'GET', 'HEAD', 'OPTIONS' => 'view',
            'PUT', 'PATCH' => 'update',
            'DELETE' => 'delete',
            default => 'create',
        };
    }

    /**
     * The modules offered to an account: those its plan includes (null plan_module = always).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function forAccount(\App\Models\Account $account): array
    {
        return array_filter(self::MODULES, fn (array $m) => $m['plan_module'] === null || $account->hasModuleEnabled($m['plan_module']));
    }
}
