<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Cache;
use App\Traits\LogsActivity;

class Account extends Model
{
    use LogsActivity;

    /** IMPLEMENT: Dynamic Route Master with Super-Admin Bypass & Global Audit Tracking — module label shown in the Activity Logs UI. */
    protected string $auditModuleName = 'Account Management';
    use HasFactory;

    /**
     * Runtime Query Caching (Performance & Database Optimization audit)
     * — findCached() is used everywhere this app resolves "the tenant
     * account for this request" (ResolvesTenantAccount::resolveAccount(),
     * called on nearly every tenant-scoped controller action), which was
     * previously a fresh Account::findOrFail() on every single request.
     * 60-minute TTL matches the spec; the booted() hooks below flush the
     * entry the moment the row actually changes (save OR delete) so a
     * status/allowed_modules update is never masked by a stale cache —
     * this is deliberately a model-level cache-and-invalidate pair
     * rather than scattered manual Cache::forget() calls in every
     * controller that can mutate an Account, so a future update path
     * can't forget to invalidate it.
     */
    protected static function booted(): void
    {
        // Manage Clients red-team fix (2026-12-02): a Super Admin lock on the status ends the
        // moment the account is active again, whichever path re-activated it.
        static::saving(function (Account $account) {
            // Only touch the column when it is set (also keeps a deploy safe before the migration runs).
            if ($account->isDirty('status') && $account->status === 'active' && $account->suspended_by_super_admin) {
                $account->suspended_by_super_admin = false;
            }
        });
        static::saved(fn (Account $account) => Cache::forget(self::cacheKey($account->id)));
        static::deleted(fn (Account $account) => Cache::forget(self::cacheKey($account->id)));

        // Super Admin WhatsApp Device Integration — the one reserved
        // is_platform_device row (see platformDevice() below) is not a
        // real client: excluded from every ordinary query (client lists,
        // analytics counts, the device-overview table, billing's account
        // dropdown, tenant resolution via findCached()/find()) by
        // default, so no controller has to remember to filter it out by
        // hand. Only platformDevice() reaches it, via
        // withoutGlobalScope().
        static::addGlobalScope('exclude_platform_device', function (Builder $query) {
            $query->where('is_platform_device', false);
        });
    }

    /**
     * Super Admin WhatsApp Device Integration — the Super Admin's own
     * WhatsApp test connection, used by MessageTemplateController::test()
     * to fire a real WhatsApp send for ANY approved-or-pending template
     * regardless of which client it belongs to (or whether it belongs to
     * one at all). Lazily created on first use — no seeder, no manual
     * provisioning step, same "get or create a singleton row" pattern as
     * MailSetting::currentCached() elsewhere in this codebase — rather
     * than requiring you to run a seeder for a single reserved row.
     *
     * Also lazily provisions a never-expiring 'qr'-engine, 'unlimited'
     * subscription the first time this account is created — both
     * WhatsAppEngineFactory::make() and PaymentAlertDispatcher::
     * isWhatsAppDisconnected() key off currentSubscription->engine_type,
     * and this row has no real plan/billing behind it (price_paid stays
     * 0, it is never shown on any billing screen, and test() never
     * deducts from used_messages — a test-fire must never consume a real
     * quota). 'qr' specifically, not 'meta' — the "WhatsApp scan option"
     * this exists for is a Baileys QR pairing, the same flow
     * QRScannerModal already drives for every tenant.
     */
    public static function platformDevice(): self
    {
        $account = static::withoutGlobalScope('exclude_platform_device')
            ->firstOrCreate(
                ['is_platform_device' => true],
                ['company_name' => 'Super Admin — WhatsApp Test Device', 'status' => 'active'],
            );

        if ($account->subscriptions()->doesntExist()) {
            $account->subscriptions()->create([
                'engine_type' => 'qr',
                'billing_model' => 'unlimited',
                'rate_per_message' => null,
                'total_allocated_messages' => null,
                'used_messages' => 0,
                'price_paid' => 0,
                'payment_mode' => 'cash',
                'starts_at' => now(),
                'expires_at' => null,
                'status' => 'active',
            ]);
        }

        return $account;
    }

    public static function cacheKey(int $id): string
    {
        return "account:{$id}";
    }

    /** Cached Account::find($id) — returns null (and caches the miss briefly) exactly like find() would. */
    public static function findCached(int $id): ?self
    {
        return Cache::remember(self::cacheKey($id), 3600, fn () => self::find($id));
    }

    /**
     * Absolute Super Admin Control — canonical catalog of feature/module
     * slugs a Super Admin can start/stop per client via
     * AccountController::updatePermissions(). Mirrors the permission-gated
     * items in frontend-app's AppLayout NAV_ITEMS; keep both lists in sync
     * by hand (there is no shared source of truth across the two apps).
     * Only 'team_management' is actually enforced server-side today (see
     * TeamController::store()) — the rest are stored/toggleable and hidden
     * client-side when disabled, per the scope of this feature's spec.
     *
     * @var list<string>
     */
    /**
     * Super Admin Client Provisioning refactor — the client's coarse
     * business-category, distinct from the granular per-feature
     * `allowed_modules` checklist above: this drives which WIDGET SET
     * DashboardPage.tsx renders (WhatsApp-only / Social-only / hybrid
     * "both"), while `allowed_modules` continues to drive the sidebar's
     * per-feature checklist. Deliberately two separate fields rather
     * than deriving one from the other — conflating "which dashboard
     * layout" with "which of 15 individual features" would make either
     * concept impossible to reason about on its own. See this
     * refactor's audit report.
     *
     * @var list<string>
     */
    public const MODULE_ASSIGNMENTS = ['whatsapp_messaging', 'social_media', 'both'];

    public const MODULES = [
        'dashboard',
        'whatsapp_setup',
        'send_alert',
        'analytics',
        'chatbot',
        'billing',
        'developer_api',
        'team_management',
        'notifications',
        // Client Management, User Creation, Multi-Role Permissions &
        // Feature Module Checklists refactor — six new checklist rows.
        // The spec's 8-item checklist also lists "WhatsApp Chatbot &
        // Rules" and "Team Users": deliberately NOT new slugs here —
        // "Team Users" already exists above as 'team_management'
        // (enforced both client- and server-side already), and
        // "WhatsApp Chatbot & Rules" is rendered in the checklist UI as
        // one combined checkbox over the two EXISTING 'whatsapp_setup'
        // + 'chatbot' slugs rather than a new, parallel, unenforced
        // slug that would duplicate what already works. See
        // CreateAccountModal.tsx's module-checklist section and this
        // refactor's audit report for the full slug-to-checklist-row
        // mapping and the reasoning above.
        'meta_ads',
        'social_inbox',
        'lead_crm',
        'comment_automation',
        'reports',
        'templates',
        // "Module & Feature Access" modal reorganization (3 categories +
        // Master Category checkboxes + Quick Plan presets) — two new
        // slugs. 'device_settings' maps to a superAdminOnly nav item
        // with no requiresModule (same disclosed no-op precedent as
        // 'templates'); 'social_accounts' closes a previously-disclosed
        // gap by gaining a real `requiresModule` gate on its nav item.
        // See frontend-app's types/account.ts CORE_COMMON_MODULES /
        // WHATSAPP_SUITE_MODULES / SOCIAL_SUITE_MODULES and this
        // refactor's audit report.
        'device_settings',
        'social_accounts',
        // Message Logs Governance Fix — previously piggybacked on the
        // generic 'analytics' slug (a Core Common module), so a Super
        // Admin could not gate it independently of the Analytics page.
        // Re-homed under the WhatsApp Messaging Suite as its own slug.
        // See routes/api.php's module.guard wrap and frontend-app's
        // types/account.ts WHATSAPP_SUITE_MODULES for the other half.
        'message_logs',
        // Group Messaging Step 1 — Custom Contact Groups, a paid
        // addon. See ContactGroup/ContactGroupMember models and their
        // creating migrations; also under WHATSAPP_SUITE_MODULES in
        // frontend-app's types/account.ts.
        'contact_groups',
        // Phase 11 Task 1 — the switch for the whole Industry Modules area (per-industry
        // access additionally needs the industry's capability and an assignment).
        'industry_modules',
    ];

    protected $fillable = [
        // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 1). No
        // endpoint sets either of these yet in this phase (the schema +
        // relationships + scoping engine only) — listed here so a future
        // phase's provisioning endpoint can mass-assign them without a
        // second Account.php edit.
        'account_type',
        'agent_id',
        'company_name',
        'primary_phone',
        'status',
        // Module 9 — requests/minute allowed on the external Developer API.
        'api_rate_limit_per_minute',
        // Absolute Super Admin Control — per-client module toggles.
        'allowed_modules',
        'addon_modules',
        // Plan restructure (2026-10-15) — true: the menu modules come from the plan (see effectiveModules()).
        'modules_from_plan',
        // Super Admin Client Provisioning, Client Admin Mapping, User
        // Limits, Granular Permission Matrix & Adaptive Dashboards
        // refactor — see the creating migration's docblock and
        // MODULE_ASSIGNMENTS above.
        'max_users_limit',
        'module_assignment',
        // Super Admin WhatsApp Device Integration — see platformDevice().
        'is_platform_device',
        // Social Media Marketing & Meta Ads Automation Expansion (Phase 1).
        // Per-platform toggles; see the creating migration's docblock for
        // why these default false rather than following allowed_modules'
        // "null = everything enabled" precedent.
        'allow_facebook',
        'allow_instagram',
        'allow_linkedin',
        'allow_youtube',
        // Social Media Marketing & Meta Ads Automation Expansion (Final
        // Phase) — White-Label Automated PDF Reporting. See the creating
        // migration's docblock: Super-Admin-set only, same tier as
        // company_name/primary_phone above (no tenant self-service
        // profile endpoint exists for any of these).
        'logo_url',
        'brand_accent_color',
        // Social/Ads Launcher Overhaul — Step 1 (Gemini Pro Engine).
        // Genuinely per-tenant AI provider key override — see the
        // creating migration's docblock for the full 3-tier resolution
        // order (tenant -> platform social_provider_configs -> env).
        // Super-Admin-set via the same AccountController::update()
        // endpoint as logo_url/brand_accent_color above.
        'gemini_api_key',
    ];

    /**
     * gemini_api_key is a secret (a tenant's own AI provider credential)
     * and must never round-trip into a JSON response the way every other
     * $fillable Account attribute does by default — this app had no
     * $hidden array on Account at all before this, because nothing
     * secret lived on this model until now. Mirrors SocialProviderConfig
     * ::$hidden's treatment of its own client_secret/webhook_verify_token.
     *
     * @var list<string>
     */
    protected $hidden = [
        'gemini_api_key',
    ];

    protected function casts(): array
    {
        return [
            'allowed_modules' => 'array',
            'addon_modules' => 'array',
            'modules_from_plan' => 'boolean',
            'max_users_limit' => 'integer',
            // 3-Tier Hierarchy (Phase 1).
            'agent_id' => 'integer',
            'is_platform_device' => 'boolean',
            'suspended_by_super_admin' => 'boolean',
            'allow_facebook' => 'boolean',
            'allow_instagram' => 'boolean',
            'allow_linkedin' => 'boolean',
            'allow_youtube' => 'boolean',
            // Developer API server IP binding (see the add_server_ip_binding_to_accounts migration).
            'ip_edit_count' => 'integer',
            'ip_registered_at' => 'datetime',
            'last_ip_updated_at' => 'datetime',
            // Same Crypt::encryptString/decryptString transparent cast
            // used for SocialProviderConfig's secret columns.
            'gemini_api_key' => 'encrypted',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 1) — the Agent
     * (Reseller) account that provisioned this account, when this is a
     * Client nested under an Agent rather than a direct/platform client.
     * Null for a direct client and for an Agent account itself (Agents
     * are not themselves nested under another Agent in this phase).
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'agent_id');
    }

    /**
     * 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 1) — every
     * Client account this Agent owns. Only meaningful when this
     * account's own account_type is 'agent'; empty for a plain client,
     * since nothing else points its agent_id at one.
     */
    public function subClients(): HasMany
    {
        return $this->hasMany(self::class, 'agent_id');
    }

    /**
     * 3-Tier Hierarchy (Phase 1) — every Account row that is itself an
     * Agent (Reseller), independent of who owns it.
     */
    public function scopeAgentsOnly(Builder $query): Builder
    {
        return $query->where('account_type', 'agent');
    }

    /**
     * 3-Tier Hierarchy (Phase 1) — every account owned by the given
     * Agent. Used by AccountController's Super-Admin ?agent_id= filter
     * and by its Agent-scoping guard (an Agent's own user can never see
     * another Agent's clients, regardless of what it passes as
     * ?agent_id= or a route {id}).
     */
    public function scopeOwnedByAgent(Builder $query, int $agentId): Builder
    {
        return $query->where('agent_id', $agentId);
    }

    /**
     * The account's primary Admin user (created alongside the account in
     * AccountController::store). Oldest Admin wins if more than one exists.
     */
    public function owner(): HasOne
    {
        return $this->hasOne(User::class)
            ->whereHas('roles', fn ($q) => $q->where('name', 'admin'))
            ->oldest();
    }

    /**
     * Full subscription history for this account. AccountController::updateSubscription
     * intentionally extends the *current* row in place (matches "extend validity"
     * in the spec) rather than inserting a new row on every change; a new row is
     * only created by AccountController::store.
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** Group Messaging Step 1 — every named contact list this account owns, including the AccountController::store()-created default. */
    public function contactGroups(): HasMany
    {
        return $this->hasMany(ContactGroup::class);
    }

    /**
     * Phase 6 CRM Task 1 — the first level of the CRM's ownership chain,
     * Account -> Contacts -> CRM Leads. Distinct from contactGroups()
     * above: a ContactGroup is a broadcast list, a Contact is a person.
     * See Contact's creating migration for why the two are separate.
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    /** Phase 6 CRM Task 7 — this tenant's CRM lead tags. */
    public function crmTags(): HasMany
    {
        return $this->hasMany(CrmTag::class);
    }

    /**
     * The most recently started subscription row. Determined by max(starts_at)
     * rather than a mutable is_current flag, so there is no risk of two rows
     * both being "current" at once.
     */
    public function currentSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->ofMany('starts_at', 'max');
    }

    /**
     * Module 4 — this account's Baileys QR-engine connection record
     * (status kept in sync by qr-engine-service's internal webhook).
     */
    public function whatsAppSession(): HasOne
    {
        return $this->hasOne(WhatsAppSession::class);
    }

    /**
     * Phase 1 Foundation — this account's granted capability entitlements
     * (account_entitlements). Required by AccessControlService::canTenant().
     * See the Phase 1 plan, Step 5/7.
     */
    public function entitlements(): HasMany
    {
        return $this->hasMany(AccountEntitlement::class);
    }

    /**
     * Phase 1 Foundation — this account's per-capability usage/quota
     * counters (usage_quotas). See the Phase 1 plan, Step 5.
     */
    public function usageQuotas(): HasMany
    {
        return $this->hasMany(UsageQuota::class);
    }

    /**
     * Account-level admin gate: Super Admin can suspend an account outright,
     * independent of whether its subscription/billing is otherwise fine.
     */
    /**
     * The Super Admin's own "Platform (Super Admin)" account (account_type
     * 'super_admin', see App\Services\Crm\PlatformCrmAccount). It has no
     * plan or subscription of its own: Social / Ads / CRM target checks treat
     * it as entitled and never expired (it is still subject to suspension
     * and module switches).
     */
    public function isPlatformAccount(): bool
    {
        return $this->account_type === \App\Services\Crm\PlatformCrmAccount::ACCOUNT_TYPE;
    }

    public function isAdministrativelyActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * Manage Clients red-team fix (2026-12-02): suspending an Agent also stops its sub-clients
     * (login, session tokens and API keys). Only 'suspended' cascades; an expired Agent plan
     * does not cut off clients who paid for their own plan.
     */
    public function isSuspendedThroughAgent(): bool
    {
        if ($this->agent_id === null) {
            return false;
        }

        return self::findCached((int) $this->agent_id)?->status === 'suspended';
    }

    /**
     * Used by SubscriptionGuardMiddleware. True only if the account itself
     * isn't suspended/expired AND its current subscription is 'active'.
     */
    public function hasActiveSubscription(): bool
    {
        if (! $this->isAdministrativelyActive()) {
            return false;
        }

        $subscription = $this->currentSubscription;

        return $subscription !== null && $subscription->isActive();
    }

    /**
     * User-facing text for every 'quota_exhausted' send failure
     * (DirectMessageDispatcher, TemplateMessageDispatcher,
     * GroupMessageDispatcher, GroupDirectMessageDispatcher,
     * ExternalAlertController) — called only once hasActiveSubscription()
     * has already returned false. Stays the original generic wording for
     * every case except one: a 'per_message' subscription that is
     * SPECIFICALLY quota-exhausted (not administratively suspended, not
     * expired by date, not simply absent) gets a wallet-balance-specific
     * message instead, since "message quota is exhausted" is a confusing
     * way to describe "the rupee balance can no longer cover one more
     * message at the current rate" to a per_message admin who thinks in
     * rupees, not a message-count cap they never set directly (it's the
     * server-computed floor(price_paid / rate) — see AccountController).
     * Routes the caller to whichever party can act on it, mirroring
     * QuotaRequestController's own Agent-vs-Super-Admin routing exactly.
     */
    public function quotaExhaustedMessage(): string
    {
        $subscription = $this->currentSubscription;

        // 2026-10-17 -- the Meta plans pay per message from the message wallet.
        if (\App\Services\Billing\MessageWalletService::appliesTo($subscription) && $subscription->computeStatus() === 'active') {
            return 'Your message wallet balance is too low to send this message. Recharge your wallet on the Billing page.';
        }

        if (
            $subscription
            && $subscription->billing_model === 'per_message'
            && $subscription->rate_per_message !== null
            && $subscription->computeStatus() === 'exhausted'
        ) {
            $rate = (float) $subscription->rate_per_message;
            $balance = max((float) $subscription->price_paid - ($rate * $subscription->used_messages), 0);
            $reviewer = $this->agent_id !== null ? 'your Agent' : 'your Super Admin';

            return sprintf(
                'Insufficient balance: ₹%s remaining, ₹%s needed per message. Add funds or contact %s to top up.',
                number_format($balance, 2),
                number_format($rate, 2),
                $reviewer
            );
        }

        return 'This account has no active subscription, or its message quota is exhausted.';
    }

    /**
     * 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 2) — Hierarchical
     * Module Delegation Engine. The full set of modules this account can
     * ACTUALLY use right now, after applying the live hierarchy cap: an
     * Agent (or a direct/platform client with no agent_id) is capped only
     * by its own allowed_modules; a Client nested under an Agent is
     * additionally capped by whatever that Agent CURRENTLY has. Recomputed
     * on every call rather than stored — if Super Admin narrows an Agent's
     * own modules, every one of that Agent's Sub-Clients loses the same
     * module immediately, with no need to touch each Sub-Client's row (see
     * AccountService::resolveDelegatedModules() for the complementary,
     * write-time half of this: what an AGENT is allowed to newly GRANT).
     * null allowed_modules still means "every module" at each tier, same
     * zero-regression convention hasModuleEnabled() already used.
     *
     * Deliberately only ONE hop up (not recursive beyond the immediate
     * agent_id row): this phase's model is exactly Super Admin -> Agent ->
     * Client, and agent_id has no DB-level FK on this project's sqlite
     * default (see this hierarchy's first migration's docblock) to rule
     * out a malformed cycle. Stopping at one hop means a cycle degrades to
     * "capped by that one row's own allowed_modules" instead of an
     * infinite loop.
     *
     * Uses Account::findCached() (not a plain query) for the agent
     * lookup — the same cached-and-invalidated-on-save accessor every
     * other "resolve a tenant account by id" call in this app already
     * uses, so this adds no new N+1 query pattern.
     *
     * @return list<string>
     */
    public function effectiveModules(): array
    {
        return $this->resolveModules(true);
    }

    /**
     * The modules switched on for this account WITHOUT its plan's limit: only
     * explicit switch-offs (allowed_modules, the Agent's own modules, Route
     * Master's kill switch) count. Owner decision (2026-09-30): a Super Admin
     * acting for a client is not held to that client's plan — this is the check
     * for them.
     */
    public function hasModuleSwitchedOn(string $module): bool
    {
        return in_array($module, $this->resolveModules(false), true);
    }

    /**
     * Why $module is unavailable: null = available; 'not_in_plan' = the
     * client's plan does not include it (an upgrade opens it); 'disabled' =
     * switched off (allowed_modules, Agent, kill switch). Callers turn
     * 'not_in_plan' into their "upgrade your plan" (capability) refusal.
     */
    public function moduleDenial(string $module): ?string
    {
        if ($this->hasModuleEnabled($module)) {
            return null;
        }

        return $this->hasModuleSwitchedOn($module) ? 'not_in_plan' : 'disabled';
    }

    /** @return list<string> */
    private function resolveModules(bool $applyPlan): array
    {
        // BUILD: Fully Dynamic Categorized Route Master & Nested
        // Permission Matrix UI — dynamic, DB-driven kill switch layered
        // on top of the existing allowed_modules hierarchy below (see
        // SystemRoute::activePermissionKeys()'s docblock). null means
        // "route master not seeded yet / no restriction", so this is a
        // pure no-op for every environment before this feature's seeder
        // runs — zero regression for the existing intersect logic that
        // follows.
        $activeKeys = SystemRoute::activePermissionKeys();

        // Plan restructure (2026-10-15): a client on a plan gets the modules its capabilities
        // open (PlanModules) — the plan decides. An explicit allowed_modules list can still
        // only narrow that (a Super Admin switch-off); it never adds a module the plan lacks.
        // 2026-10-18 -- a plan-based client gets Contact Groups only from its plan (planModules()),
        // not as the free baseline: the CRM plan's QR number must not send group messages.
        $fromPlan = $applyPlan && $this->modules_from_plan && $this->account_type === 'client';
        if ($fromPlan) {
            $own = $this->planModules();
            if ($this->allowed_modules !== null) {
                $own = array_values(array_intersect($own, $this->allowed_modules));
            }
        } else {
            $own = $this->allowed_modules ?? self::MODULES;
        }
        // Paid module add-ons are added on top (QA fixes, 2026-10-14): see
        // migration 2026_10_16_100000_add_addon_modules_to_accounts.
        if (! empty($this->addon_modules)) {
            $own = array_values(array_unique([...$own, ...array_intersect((array) $this->addon_modules, self::MODULES)]));
        }
        if ($activeKeys !== null) {
            $own = array_values(array_intersect($own, $activeKeys));
        }

        if ($this->agent_id === null) {
            return $fromPlan ? array_values(array_unique($own)) : self::withFreeBaselineModules($own);
        }

        $agentAccount = self::findCached($this->agent_id);

        if ($agentAccount === null) {
            // Dangling agent_id (its Agent account no longer resolves).
            // Fail CLOSED to zero modules rather than silently treating a
            // missing agent as "no cap" — currently unreachable in
            // practice (no account-deletion endpoint exists anywhere in
            // this codebase, per this hierarchy's first migration's
            // docblock), kept only so this method never mis-grants if
            // that ever changes.
            return $fromPlan ? [] : self::withFreeBaselineModules([]);
        }

        $agentOwnModules = $agentAccount->allowed_modules ?? self::MODULES;
        if ($activeKeys !== null) {
            $agentOwnModules = array_values(array_intersect($agentOwnModules, $activeKeys));
        }

        $own = array_values(array_intersect($own, $agentOwnModules));

        return $fromPlan ? $own : self::withFreeBaselineModules($own);
    }

    /**
     * Modules every account always has, regardless of allowed_modules/the Agent-Client hierarchy
     * above — a standing exception to "the account's plan decides", for a module that is no longer
     * something a plan can restrict at all.
     *
     * `contact_groups` (2026-10-07, disclosed, owner instruction): Custom Contact Groups (internal
     * segment lists — each member gets their own DM) are now a free, always-on baseline feature for
     * every account holding `send-messages`, never gated by allowed_modules/module.guard. Native
     * WhatsApp Groups (a real group chat) remain the chargeable, plan-limited half of this same
     * route surface — gated separately, by the `whatsapp_groups` capability (NativeGroupEntitlement)
     * and a numeric term allowance (CustomGroupAccessService), neither of which this list controls.
     *
     * @param  list<string>  $modules
     * @return list<string>
     */
    /**
     * The modules this account's held capabilities open (active entitlements:
     * the plan's bundle plus any manual grant). See PlanModules.
     *
     * @return list<string>
     */
    public function planModules(): array
    {
        // One query: the slugs of the capabilities this account holds right now.
        $slugs = $this->entitlements()->active()
            ->join('capabilities', 'capabilities.id', '=', 'account_entitlements.capability_id')
            ->pluck('capabilities.slug')
            ->all();

        // Contact Groups with sending or native groups (not CRM alone); the setup page with a WhatsApp
        // engine (the CRM plan sends only from the CRM, 2026-10-17); no team page on a single-user plan.
        return \App\Services\Access\PlanModules::forPlanTerms($slugs, $this->currentSubscription?->engine_type, $this->userLimit());
    }

    private static function withFreeBaselineModules(array $modules): array
    {
        return array_values(array_unique([...$modules, 'contact_groups']));
    }

    /** Phase 11 Task 1 — the industries this account operates in. */
    public function industries(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AccountIndustry::class);
    }

    /**
     * Absolute Super Admin Control — whether this client currently has the
     * given module/feature enabled. Delegates to effectiveModules() (Phase
     * 2 of the 3-Tier Hierarchy) so the check is capped by the live
     * Agent-Client hierarchy, not just this account's own allowed_modules
     * column — zero behavior change for any account with no agent_id
     * (effectiveModules() reduces to the exact same "null = everything,
     * else in_array" check this method used to do inline).
     */
    public function hasModuleEnabled(string $module): bool
    {
        return in_array($module, $this->effectiveModules(), true);
    }

    /**
     * Super Admin Client Provisioning refactor — User Limits.
     * max_users_limit === null means unlimited (the default for every
     * account until a Super Admin sets a cap — same zero-regression
     * convention as hasModuleEnabled() above). Counts EVERY user on the
     * account, including the primary Admin/owner, since the limit is a
     * total-headcount cap on the account, not a "team members besides
     * the owner" cap.
     */
    public function hasReachedUserLimit(): bool
    {
        $limit = $this->userLimit();
        if ($limit === null) {
            return false;
        }

        return $this->users()->count() >= $limit;
    }

    /**
     * The account's user cap: the Super Admin's per-account max_users_limit
     * when set (an override, e.g. extra seats sold), else the running plan's
     * max_users (plan restructure, 2026-10-15). NULL = unlimited.
     */
    public function userLimit(): ?int
    {
        if ($this->max_users_limit !== null) {
            return (int) $this->max_users_limit;
        }

        $planLimit = $this->currentSubscription?->max_users;

        return $planLimit === null ? null : (int) $planLimit;
    }

    /**
     * Social Media Marketing & Meta Ads Automation Expansion (Phase 1).
     * Maps a SocialAccount::ASSET_TYPES value to the allow_* column that
     * gates it. 'meta_ad_account' is deliberately bundled under
     * allow_facebook (the spec names four PLATFORM toggles — facebook,
     * instagram, linkedin, youtube — not a separate "ads" toggle; a Meta
     * Ad Account is part of the same Meta/Facebook Business grant as
     * Pages) — a disclosed interpretation, easy to split into its own
     * column later if Super Admin wants Ads gated independently of Pages.
     * Unknown asset types fail closed (false), not open.
     */
    public function hasSocialPlatformEnabled(string $assetType): bool
    {
        // The Super Admin's own Platform account may connect every Meta asset.
        if ($this->isPlatformAccount() && in_array($assetType, ['facebook_page', 'meta_ad_account', 'instagram'], true)) {
            return true;
        }
        // A client on a plan (2026-10-19): the plan decides, like its menu. A plan with Social / Ads
        // (Meta Pro) opens Social Accounts, so its Meta assets may be connected without the old
        // per-account allow_* switches, which nobody sets for plan clients any more.
        if ($this->planAllowsMetaAssets() && in_array($assetType, ['facebook_page', 'meta_ad_account', 'instagram'], true)) {
            return true;
        }

        return match ($assetType) {
            'facebook_page', 'meta_ad_account' => (bool) $this->allow_facebook,
            'instagram' => (bool) $this->allow_instagram,
            'linkedin_page' => (bool) $this->allow_linkedin,
            'youtube_channel' => (bool) $this->allow_youtube,
            default => false,
        };
    }

    /** A plan-driven client whose plan opens Social Accounts (the social or ads capability). */
    public function planAllowsMetaAssets(): bool
    {
        return $this->modules_from_plan && $this->account_type === 'client' && $this->hasModuleEnabled('social_accounts');
    }
}
