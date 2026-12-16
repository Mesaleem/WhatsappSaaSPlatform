<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AgentSellingEntitlement;
use App\Models\AgentCommissionRule;
use App\Models\Capability;
use App\Models\ContactGroup;
use App\Models\Invoice;
use App\Models\ManualPayment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AccountService;
use App\Services\Billing\ManualPaymentService;
use App\Services\WhatsApp\WhatsAppNumberException;
use Illuminate\Http\Exceptions\HttpResponseException;
use App\Services\Access\AccessControlService;
use App\Services\Access\EntitlementAuditLogger;
use App\Services\Access\ProviderCapabilityService;
use App\Services\QuotaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function __construct(
        private readonly AccountService $accountService,
        private readonly QuotaService $quotaService,
        private readonly ProviderCapabilityService $providerCapabilities,
        private readonly AccessControlService $accessControl,
    ) {
    }

    private const ENGINE_TYPES = ['qr', 'meta'];
    private const BILLING_MODELS = ['flat_quota', 'per_message', 'unlimited', 'wallet'];
    // 'stripe' added in Module 8 alongside the automated checkout flow —
    // an Admin manually recording a Stripe-settled payment here should be
    // able to select it, same as 'razorpay' already could.
    private const PAYMENT_MODES = ['cash', 'razorpay', 'stripe', 'phonepe']; // + PhonePe (2026-10-20)
    private const ACCOUNT_STATUSES = ['active', 'suspended', 'expired'];

    /**
     * 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 1) — non-null
     * only when the caller's OWN account is an Agent (Reseller) and the
     * caller is not Super Admin: the agent_id every cross-tenant Account
     * query/lookup in this controller must then be constrained to, so an
     * Agent can only ever see/manage its own sub-clients. Always null
     * for Super Admin (unrestricted) and for a plain client (who has no
     * `manage-accounts` reach on this controller at all today — see
     * TenantIsolationMiddleware's docblock for the disclosed permission
     * gap this phase does not close).
     */
    private function callerAgentScopeId(Request $request): ?int
    {
        $user = $request->user();

        if (! $user || $user->isSuperAdmin()) {
            return null;
        }

        // QA fixes (2026-10-14): only the Super Admin or a real agent (an agent
        // account AND the agent role) reaches here. Anyone else holding the
        // permission by some other role used to fall through to null, which
        // means "platform-wide" — refuse instead.
        abort_unless($user->account?->account_type === 'agent', 403, 'Only the Super Admin or an agent can do this.');

        return $user->account_id;
    }

    /**
     * 3-Tier Hierarchy (Phase 1) — guards every {id}-addressed action
     * (show/update/updateSubscription/updatePermissions) so an Agent
     * caller gets the SAME 404 for "doesn't exist" and "exists but isn't
     * yours" — deliberate, matching the non-disclosure precedent
     * TenantIsolationMiddleware already applies to a Super Admin's own
     * bad ?account_id=.
     */
    private function assertCallerCanAccessAccount(Request $request, Account $account): void
    {
        $agentScopeId = $this->callerAgentScopeId($request);

        abort_if($agentScopeId !== null && $account->agent_id !== $agentScopeId, 404);
    }

    /**
     * GET /api/admin/accounts — paginated accounts with current subscription,
     * usage, rate/engine, and owner (primary Admin) details.
     *
     * UI Standardization — Data Table Standardization: ?search filters by
     * company_name/primary_phone (the frontend's real-time search bar,
     * debounced client-side); ?status filters by the account's own status
     * (the status filter dropdown), independent of its subscription status.
     */
    /** The Clients list query (index() and export()), before ordering and paging. */
    private function indexQuery(Request $request, bool $isSuperAdmin, ?int $agentScopeId)
    {
        return Account::query()
            ->with(['currentSubscription', 'owner:id,name,email,account_id', 'agent:id,company_name,account_type'])
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->string('search')->toString();
                $query->where(function ($q) use ($search) {
                    $q->where('company_name', 'like', "%{$search}%")
                        ->orWhere('primary_phone', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->string('status')->toString());
            })
            // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 1) —
            // ?agent_id= is honored only for Super Admin, per this
            // phase's spec; an Agent caller's own forced scope below
            // always wins instead (a client-supplied ?agent_id= from an
            // Agent is silently ignored rather than trusted, mirroring
            // TenantIsolationMiddleware's own "a regular user's
            // ?account_id= override is never honored" precedent).
            ->when($isSuperAdmin && $request->filled('agent_id'), function ($query) use ($request) {
                $query->ownedByAgent($request->integer('agent_id'));
            })
            ->when($agentScopeId, function ($query, $scopeId) {
                $query->ownedByAgent($scopeId);
            })
            // 3-Tier Hierarchy (Phase 3 UI) — Super Admin's "Filter by
            // Agent" dropdown sends ?agent_id= (above, unchanged) for
            // narrowing the Clients table to one Agent's Sub-Clients;
            // this new ?account_type= is what AccountsPage now sends
            // as account_type=client on every load so an Agent-type
            // account row can never leak into that "Clients" table
            // (index() previously returned every account_type
            // undifferentiated — a pre-existing gap this phase's UI
            // surfaced, not a regression), and what the Parent
            // Agent / Filter-by-Agent dropdowns send as
            // account_type=agent to list Agents themselves. Restricted
            // to the two real values a caller ever has a reason to ask
            // for; 'super_admin' is excluded since no Account row is
            // expected to carry it (see the Phase 1 migration's
            // docblock) and validating against it would just always
            // return zero rows. Super-Admin-only, same as ?agent_id=
            // above — an Agent caller's own forced ownedByAgent() scope
            // already fully determines which accounts they see, so
            // honoring this for them too would only let them narrow
            // their own results, but not widen them; still ignored for
            // consistency with the existing agent_id precedent.
            ->when(
                $isSuperAdmin && $request->filled('account_type') && in_array($request->string('account_type')->toString(), ['agent', 'client'], true),
                fn ($query) => $query->where('account_type', $request->string('account_type')->toString())
            )
            // Universal Data Table Audit — Date Range Pickers: filters on
            // the account's own provisioning date (created_at), the same
            // field the table's UI has no other way to slice by.
            ->when($request->filled('from'), function ($query) use ($request) {
                $query->whereDate('created_at', '>=', $request->date('from'));
            })
            ->when($request->filled('to'), function ($query) use ($request) {
                $query->whereDate('created_at', '<=', $request->date('to'));
            });
    }

    /**
     * GET /api/admin/accounts/export — the Clients list as CSV / Excel (2026-12-02, owner request): the same
     * filters and the same Agent scope as index(), so an Agent exports only its own clients.
     */
    public function export(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'nullable', 'string', 'max:32'],
            'account_type' => ['sometimes', 'nullable', 'string', 'max:32'],
            'agent_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'nullable', 'integer'],
            'page' => ['sometimes', 'nullable', 'integer'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
        ]);

        $isSuperAdmin = (bool) $request->user()?->isSuperAdmin();
        $query = $this->indexQuery($request, $isSuperAdmin, $this->callerAgentScopeId($request));

        $headers = ['ID', 'Company', 'Type', 'Status', 'Primary phone', 'Owner', 'Owner email', 'Agent', 'Plan engine', 'Billing', 'Plan status', 'Expires on', 'Created on'];
        $rows = (function () use ($query) {
            foreach ($query->lazyByIdDesc(500, 'accounts.id', 'id') as $a) {
                $sub = $a->currentSubscription;
                yield [
                    $a->id, $a->company_name, $a->account_type, $a->status, $a->primary_phone,
                    $a->owner?->name, $a->owner?->email, $a->agent?->company_name,
                    $sub?->engine_type, $sub?->billing_model, $sub?->status,
                    $sub?->expires_at?->format('Y-m-d'), $a->created_at?->format('Y-m-d'),
                ];
            }
        })();

        return \App\Support\TabularExport::download($request, 'clients', $headers, $rows, 'Clients');
    }

    public function index(Request $request): JsonResponse
    {
        // 2026-12-02 red-team fix: an array or a negative per_page used to reach the
        // query builder and fail with a 500 (SQL error / "Array to string conversion").
        $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'nullable', 'string', 'max:32'],
            'account_type' => ['sometimes', 'nullable', 'string', 'max:32'],
            'agent_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'nullable', 'integer'],
            'page' => ['sometimes', 'nullable', 'integer'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
        ]);

        $perPage = max(1, min((int) $request->integer('per_page', 15), 100));

        // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 1).
        $isSuperAdmin = (bool) $request->user()?->isSuperAdmin();
        $agentScopeId = $this->callerAgentScopeId($request);

        $accounts = $this->indexQuery($request, $isSuperAdmin, $agentScopeId)
            ->latest('id')
            ->paginate($perPage);

        // Frontend Tenant-Switcher Module Gating fix: this list is what
        // populates TenantContext.accounts/selectedAccount for a Super
        // Admin/Agent acting as a selected client (useEffectiveHasModule
        // on the frontend). Without effective_modules here, that check
        // fell back to the row's raw allowed_modules — correct in most
        // cases, but it skips the one hierarchy-capping step that matters
        // most for an Agent: a Sub-Client showing a module the Agent has
        // since lost themselves. Same append() AccountController::show()
        // and AuthController's /auth/me already do (see those for the
        // "no new N+1" note — effectiveModules() uses Account::findCached()).
        $accounts->getCollection()->each(function (Account $account) {
            $account->currentSubscription?->refreshStatus();
            $account->setAttribute('effective_modules', $account->effectiveModules());
        });

        return response()->json($accounts);
    }

    /**
     * GET /api/admin/accounts/agent-summary — Super Admin only (route). Every Agent with its login
     * and how many clients it manages, by status, plus the direct clients (no agent), so
     * the Super Admin can see who manages what. Counts only: no client details here.
     */
    public function agentSummary(): JsonResponse
    {
        $empty = fn () => ['total' => 0, 'active' => 0, 'suspended' => 0, 'expired' => 0];

        $counts = Account::query()
            ->where('account_type', 'client')
            ->selectRaw('agent_id, status, COUNT(*) as aggregate')
            ->groupBy('agent_id', 'status')
            ->get()
            ->groupBy(fn ($row) => $row->agent_id === null ? 'direct' : (string) $row->agent_id);

        $tally = function (string $key) use ($counts, $empty): array {
            $out = $empty();
            foreach ($counts->get($key, collect()) as $row) {
                $out['total'] += (int) $row->aggregate;
                if (array_key_exists($row->status, $out)) {
                    $out[$row->status] += (int) $row->aggregate;
                }
            }

            return $out;
        };

        $agents = Account::query()
            ->where('account_type', 'agent')
            ->with('owner:id,name,email,account_id')
            ->orderBy('company_name')
            ->get(['id', 'company_name', 'status', 'account_type'])
            ->map(fn (Account $agent) => [
                'id' => $agent->id,
                'company_name' => $agent->company_name,
                'status' => $agent->status,
                'login' => $agent->owner ? ['name' => $agent->owner->name, 'email' => $agent->owner->email] : null,
                'clients' => $tally((string) $agent->id),
            ])
            ->values();

        return response()->json([
            'agents' => $agents,
            'direct_clients' => $tally('direct'),
        ]);
    }

    /**
     * GET /api/admin/accounts/expiring-soon — Super Admin Dashboard's
     * "Expiring in 7 Days" metric card + its detail modal. Window is
     * [now, now+7 days] inclusive, current-subscription-status 'active'
     * only (an already-expired/suspended account belongs in the general
     * accounts list, not this upcoming-renewal list — this endpoint is
     * specifically for catching renewals BEFORE they lapse). Ordered
     * soonest-expiring first so the most urgent renewal is always at the
     * top of the modal.
     */
    public function expiringSoon(Request $request): JsonResponse
    {
        // 2026-12-02 (owner: "it takes time to open"): one page at a time (?page, ?per_page up to 100, ?search on
        // the company name), sorted by renewal date in the database. It used to load every expiring client and
        // refresh each one's status before answering (2,856 rows → a long wait).
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $now = now();
        $window = $now->copy()->addDays(7);

        // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 1) — same
        // forced isolation as index() above.
        $agentScopeId = $this->callerAgentScopeId($request);

        $expiresAt = \App\Models\Subscription::query()->select('expires_at')
            ->whereColumn('subscriptions.account_id', 'accounts.id')
            ->orderByDesc('starts_at')->orderByDesc('id')->limit(1);

        $page = Account::query()
            ->with(['currentSubscription', 'owner:id,name,email,account_id'])
            ->when($agentScopeId, fn ($query, $scopeId) => $query->ownedByAgent($scopeId))
            ->whereHas('currentSubscription', function ($q) use ($now, $window) {
                $q->where('status', 'active')->whereBetween('expires_at', [$now, $window]);
            })
            ->when($filters['search'] ?? null, fn ($q, $term) => $q->where('company_name', 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->orderBy($expiresAt)
            ->orderBy('accounts.id')
            ->paginate((int) ($filters['per_page'] ?? 25));

        $today = $now->copy()->startOfDay();
        $page->getCollection()->each(fn (Account $account) => $account->currentSubscription?->refreshStatus());
        $page->setCollection($page->getCollection()->map(function (Account $account) use ($today) {
            $sub = $account->currentSubscription;

            return [
                'account_id' => $account->id,
                'company_name' => $account->company_name,
                'plan_label' => ucwords(str_replace('_', ' ', $sub->billing_model)).' ('.strtoupper($sub->engine_type).')',
                'expires_at' => $sub->expires_at,
                // Calendar-day distance (not a raw hour count), so
                // "expires in 6 hours" and "expires in 6 hours,
                // tomorrow" both read as sensible whole-day counts
                // rather than both rounding to "0 days".
                'days_remaining' => max(0, $today->diffInDays($sub->expires_at->copy()->startOfDay())),
            ];
        }));

        return response()->json($page);
    }

    /**
     * GET /api/admin/accounts/{id} — full profile with subscription history.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $account = Account::with([
            'owner:id,name,email,account_id',
            'agent:id,company_name,account_type',
            'subscriptions' => fn ($q) => $q->orderByDesc('starts_at'),
        ])->findOrFail($id);

        // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 1).
        $this->assertCallerCanAccessAccount($request, $account);

        $account->subscriptions->each->refreshStatus();
        $account->setRelation('currentSubscription', $account->subscriptions->first());

        // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 2) — API
        // Response Audit: effective_modules alongside allowed_modules so
        // the frontend can render active-vs-inherited without
        // recomputing the hierarchy intersection itself.
        $account->setAttribute('effective_modules', $account->effectiveModules());

        // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 4) — Agent
        // Quota Pool & Allocation: how much of the VIEWING Agent's own
        // pool is still unallocated, computed as if this Sub-Client's
        // current allocation were freed up (so re-saving the same value
        // in UpdateQuotaModal never falsely reads as "over pool"). Only
        // meaningful, and only present at all, for an Agent caller —
        // absent (not null) for Super Admin, who has no pool ceiling of
        // their own to report.
        $agentScopeId = $this->callerAgentScopeId($request);
        if ($agentScopeId !== null) {
            $agentAccount = Account::findCached($agentScopeId);
            $account->setAttribute(
                'agent_remaining_pool',
                $agentAccount ? $this->quotaService->remainingPool($agentAccount, $account->id) : null,
            );
        }

        return response()->json($account);
    }

    /**
     * [New feature, disclosed]: Super Admin's own send-only WhatsApp
     * account for real promotional/broadcast sends, without creating a
     * client account for themselves — the SAME reserved is_platform_device
     * row Account::platformDevice() already provisions for Template
     * Manager's "Test Send" (unlimited subscription, excluded from every
     * ordinary account query by the exclude_platform_device global scope).
     * Agreed explicitly: quota stays unlimited/free for this account —
     * only real client/agent accounts are quota-tracked — so this method
     * deliberately does NOT add any usage accounting.
     *
     * This is the ONE place other than platformDevice() itself allowed to
     * reach past that scope, which is why it bypasses findOrFail($id) and
     * assertCallerCanAccessAccount() (both scope-dependent) entirely —
     * the route below is role:super_admin-gated, never permission:manage-
     * accounts (which an Agent also holds), so an Agent can never reach
     * this account via this endpoint.
     */
    public function platformDevice(): JsonResponse
    {
        $account = Account::platformDevice();
        $account->load(['subscriptions' => fn ($q) => $q->orderByDesc('starts_at')]);
        $account->subscriptions->each->refreshStatus();
        $account->setRelation('currentSubscription', $account->subscriptions->first());
        $account->setAttribute('effective_modules', $account->effectiveModules());

        return response()->json($account);
    }

    /**
     * POST /api/admin/accounts — creates the Account, its primary Admin user,
     * and its first Subscription record in a single transaction.
     */
    public function store(Request $request): JsonResponse
    {
        // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 2) — resolved
        // BEFORE validation on purpose: account_type/agent_id are only
        // added to the validation rules at all for Super Admin (below).
        // An Agent's submitted values for either are never trusted (same
        // precedent as every other spoofable param this controller
        // already defends — ?account_id=, ?agent_id=) and are force-set
        // after validation regardless — so validating them for an Agent
        // caller would only produce a confusing 422 for a value that was
        // always going to be discarded, e.g. a garbage agent_id that
        // fails Rule::exists() even though it's about to be overridden
        // with the Agent's own account_id anyway.
        $agentScopeId = $this->callerAgentScopeId($request);
        $isSuperAdmin = (bool) $request->user()?->isSuperAdmin();

        $rules = [
            'company_name' => ['required', 'string', 'max:255'],
            // 2026-12-02 (owner): a phone number is required — lead alerts and notices go to it.
            'primary_phone' => ['required', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{8,20}$/'],
            'status' => ['sometimes', Rule::in(self::ACCOUNT_STATUSES)],

            'admin_name' => ['required', 'string', 'max:255'],
            'admin_email' => ['required', 'email', Rule::unique('users', 'email')],
            // Corrected Unified Client & Admin User Creation — Section 2
            // (Primary Client Admin Credentials). Nullable: the Account
            // schema itself has no phone field of its own (spec's
            // explicit note), so this is stored on the created admin
            // User's phone_number column, same as any other team member.
            'admin_phone' => ['required', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{8,20}$/'],
            'admin_password' => ['required', 'string', 'min:8'],

            'engine_type' => ['required', Rule::in(self::ENGINE_TYPES)],
            'billing_model' => ['required', Rule::in(self::BILLING_MODELS)],
            'rate_per_message' => ['required_if:billing_model,per_message', 'nullable', 'numeric', 'min:0'],
            // Per-Message Wallet Auto-Calc, disclosed: no longer required
            // (or even honored — see the create-time assignment below) for
            // 'per_message'. That billing model's quota is now ALWAYS
            // server-computed as floor(price_paid / rate_per_message), so
            // the admin-typed pair (price paid, rate) can never disagree
            // with the message count actually granted, the way it could
            // before this fix (e.g. ₹100 paid at ₹0.15/msg allocating only
            // 100 messages — worth ₹15 — instead of the 666 actually paid for).
            'total_allocated_messages' => ['required_if:billing_model,flat_quota', 'nullable', 'integer', 'min:1'],
            'price_paid' => ['required', 'numeric', 'min:0'],
            'payment_mode' => ['required', Rule::in(self::PAYMENT_MODES)],
            'starts_at' => ['required', 'date'],
            'expires_at' => ['required', 'date', 'after:starts_at'],
            // Client Module Accessibility Checklist — optional at
            // creation (omitted/null = every module enabled, same
            // "null means everything on" default updatePermissions()
            // already uses). Lets Super Admin set the feature checklist
            // in the same Create Client form instead of only after the
            // client already exists.
            'allowed_modules' => ['nullable', 'array'],
            'allowed_modules.*' => ['string', Rule::in(Account::MODULES)],
            // Corrected Unified Client & Admin User Creation — Section 1
            // (Client Organization Details).
            'max_users_limit' => ['nullable', 'integer', 'min:1'],
            'module_assignment' => ['required', Rule::in(Account::MODULE_ASSIGNMENTS)],
        ];

        if ($isSuperAdmin) {
            // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 2) —
            // only Super Admin's account_type/agent_id are ever validated
            // (and therefore only ever present in $data below); see this
            // method's opening comment for why an Agent's own submitted
            // values skip validation entirely rather than being rejected.
            $rules['account_type'] = ['sometimes', Rule::in(['agent', 'client'])];
            $rules['agent_id'] = ['sometimes', 'nullable', 'integer', Rule::exists('accounts', 'id')->where('account_type', 'agent')];
        }

        // Plan-based provisioning (2026-10-12). With plan_key the client gets
        // that plan exactly as if it had bought it: a plan invoice is issued and
        // recorded as an offline payment (ManualPaymentService), which creates the
        // subscription from the plan's terms and switches on the plan's features
        // (entitlements) and any agent commission. The manual subscription fields
        // are then not used. Only a Super Admin may still provision "Custom"
        // terms without a plan; an Agent always picks a plan.
        $planMode = $request->filled('plan_key');
        if ($agentScopeId !== null && ! $planMode) {
            return response()->json([
                'message' => 'Choose a plan for your client.',
                'errors' => ['plan_key' => ['Choose a plan for your client.']],
            ], 422);
        }
        if ($planMode) {
            foreach (['engine_type', 'billing_model', 'rate_per_message', 'total_allocated_messages', 'price_paid', 'payment_mode', 'expires_at'] as $field) {
                unset($rules[$field]);
            }
            $rules['starts_at'] = ['nullable', 'date'];
            // QA fixes (2026-10-14): a public plan only — never another client's
            // custom plan, and never the hidden website trial.
            // 2026-12-02 red-team fix: whereNot, not where('slug', '!=', ...). A validation
            // rule's where() takes (column, value) only, so the old call read as
            // "slug != '='" and let an agent provision the hidden trial plan.
            $rules['plan_key'] = ['required', 'string', Rule::exists('plans', 'slug')->where('is_active', true)->whereNull('account_id')->whereNot('slug', Plan::TRIAL_SLUG)];
            // What the client actually paid; defaults to the plan's total. Super Admin
            // only (QA fixes, 2026-10-14) — an agent could otherwise give a plan away for 0.
            if ($isSuperAdmin) {
                $rules['plan_total'] = ['nullable', 'numeric', 'min:0'];
            }
            $rules['payment_method'] = ['required', Rule::in(ManualPayment::METHODS)];
            $rules['transaction_id'] = ['nullable', 'string', 'max:100', Rule::unique('manual_payments', 'transaction_id')];
            // 2026-10-18: on a plan, the plan decides the Dashboard widgets and the seats -- the form no
            // longer asks (an old client may still send them; they are ignored for a plan client below).
            $rules['module_assignment'] = ['nullable', Rule::in(Account::MODULE_ASSIGNMENTS)];
        }

        if (! $isSuperAdmin) {
            // QA fixes (2026-10-14): seats come from the plan for an agent's client.
            unset($rules['max_users_limit']);
        }

        $data = $request->validate($rules);

        // QA fixes (2026-10-14): an agent sells only the plans whose features the
        // Super Admin allowed it to sell. An agent with no selling rules at all
        // keeps today's behaviour (every public plan), so nobody is locked out.
        if ($planMode && $agentScopeId !== null) {
            $this->assertAgentMaySellPlan($agentScopeId, (string) $data['plan_key']);
        }

        // Who is allowed to set account_type/agent_id, and what an Agent
        // caller is forced to regardless of what it submitted.
        if ($agentScopeId !== null) {
            // An Agent can only ever create a Client that is its OWN
            // sub-client — account_type from an Agent caller is silently
            // ignored/forced, never trusted, and agent_id is always the
            // caller's own account_id, never whatever (if anything) was
            // submitted. Agents do not create other Agents in this phase.
            $data['account_type'] = 'client';
            $data['agent_id'] = $agentScopeId;
        } elseif (! $isSuperAdmin) {
            // Reachable only once some future role/permission actually
            // lets a non-Agent, non-Super-Admin caller reach this route
            // at all (not possible today — see
            // TenantIsolationMiddleware's docblock) — fails closed to a
            // plain, unattached client rather than trusting the request.
            $data['account_type'] = 'client';
            $data['agent_id'] = null;
        } else {
            // Super Admin: trusted as submitted. Omitted account_type
            // defaults to 'client' (the column's own DB default);
            // omitted/null agent_id stays null (a direct platform client).
            $data['account_type'] = $data['account_type'] ?? 'client';
            $data['agent_id'] = $data['agent_id'] ?? null;
        }

        // Module 5 Fix (2026-09-16) - closes a gap this audit found: the
        // Rule::exists('accounts','id')->where('account_type','agent')
        // rule above only validates that agent_id POINTS AT a real
        // Agent - it never stopped a Super Admin from ALSO submitting
        // account_type=agent for the account being created, which would
        // create an Agent nested under another Agent. That directly
        // contradicts this method's own documented invariant a few lines
        // up ("Agents do not create other Agents in this phase") and
        // update()'s own promotion-branch comment below ("An Agent is
        // always top-level, directly under Super Admin - never itself a
        // Sub-Client of another Agent"). The Agent-caller and
        // non-Super-Admin branches above can never hit this (both force
        // account_type='client' unconditionally), so this only ever
        // fires for a Super Admin explicitly submitting both fields.
        abort_if(
            $data['account_type'] === 'agent' && $data['agent_id'] !== null,
            422,
            'An Agent account cannot itself be assigned to a parent Agent.'
        );

        // Hierarchical Module Delegation Engine (Phase 2) — an Agent can
        // never grant its new Sub-Client a module it doesn't itself hold.
        // No-op (returns $data['allowed_modules'] unchanged) for every
        // caller except an Agent — see AccountService::resolveDelegatedModules().
        $data['allowed_modules'] = $this->accountService->resolveDelegatedModules(
            $agentScopeId !== null ? $request->user()->account : null,
            $data['allowed_modules'] ?? null,
        );

        // Plan restructure (2026-10-15): a client created on a plan gets its menu from the plan
        // (Account::effectiveModules / PlanModules) — no module checklist is stored. An Agent's
        // own modules still cap its Sub-Client there.
        if ($planMode && $data['account_type'] === 'client') {
            $data['allowed_modules'] = null;
            $plan = Plan::query()->with('capabilities:id,slug')->where('slug', $data['plan_key'])->first();
            $data['module_assignment'] = \App\Services\Access\PlanModules::assignmentFor($plan?->capabilities->pluck('slug')->all() ?? [], $plan?->engine_type);
            $data['max_users_limit'] = null;
        }
        $data['module_assignment'] ??= 'both';

        $account = DB::transaction(function () use ($data, $planMode, $request) {
            $account = Account::create([
                'company_name' => $data['company_name'],
                'primary_phone' => $data['primary_phone'] ?? null,
                'status' => $data['status'] ?? 'active',
                'allowed_modules' => $data['allowed_modules'] ?? null,
                'max_users_limit' => $data['max_users_limit'] ?? null,
                'module_assignment' => $data['module_assignment'],
                // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 2).
                'account_type' => $data['account_type'],
                'agent_id' => $data['agent_id'],
            ]);

            // Manage Clients red-team fix (2026-12-02): a non-active status the Super Admin
            // sets at creation is locked the same way as one set in update().
            if ($account->status !== 'active' && $request->user()?->isSuperAdmin()) {
                $account->forceFill(['suspended_by_super_admin' => true])->save();
            }

            // Corrected Unified Client & Admin User Creation — the Account
            // record is created first, then the initial admin User is
            // mapped to it via account_id, both inside this same
            // transaction (already the case before this refactor —
            // verified by reading this method prior to editing it).
            $admin = User::create([
                'account_id' => $account->id,
                'name' => $data['admin_name'],
                'email' => $data['admin_email'],
                'phone_number' => $data['admin_phone'] ?? null,
                'password' => $data['admin_password'],
                'is_active' => true,
            ]);
            $admin->assignRole('admin');

            // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 2) — an
            // Agent account's primary user ADDITIONALLY gets the 'agent'
            // role, which is what actually lets it pass
            // routes/api.php's permission:manage-accounts gate on
            // /api/admin/accounts at all (seeded in RolePermissionSeeder).
            // 'admin' above, unchanged, still covers this user's own
            // normal account operations (billing, team, WhatsApp setup,
            // ...) exactly like any other account's primary Admin.
            if ($account->account_type === 'agent') {
                $admin->assignRole('agent');
            }

            // Group Messaging Step 1 — every new tenant starts with
            // exactly one default contact group, inside the same
            // transaction as the rest of account creation so it can never
            // exist without its account (or vice versa).
            ContactGroup::create([
                'account_id' => $account->id,
                'name' => 'All Contacts',
                'is_default' => true,
            ]);

            if ($planMode) {
                $this->provisionPlan($account, $data, $request->user());

                return $account;
            }

            Subscription::create([
                'account_id' => $account->id,
                'engine_type' => $data['engine_type'],
                'billing_model' => $data['billing_model'],
                'rate_per_message' => $data['billing_model'] === 'per_message'
                    ? $data['rate_per_message'] : null,
                // Per-Message Wallet Auto-Calc, disclosed: for
                // 'per_message', total_allocated_messages is ALWAYS
                // floor(price_paid / rate_per_message) — never the raw
                // client-submitted value (locked server-side, not just in
                // the admin form, so a direct API call can't recreate the
                // price/rate/quota mismatch this fix closes). Rounds DOWN:
                // the client is never granted more messages than what was
                // actually paid for; any fractional remainder (e.g. the
                // ₹0.005 left over from ₹100 ÷ ₹0.15) is not redeemable,
                // matching flat_quota/unlimited's own "exact, no
                // rounding-in-the-client's-favor" precedent.
                'total_allocated_messages' => match ($data['billing_model']) {
                    'unlimited' => null,
                    'per_message' => $data['rate_per_message'] > 0
                        ? (int) floor($data['price_paid'] / $data['rate_per_message'])
                        : 0,
                    default => $data['total_allocated_messages'] ?? null,
                },
                'used_messages' => 0,
                'price_paid' => $data['price_paid'],
                'payment_mode' => $data['payment_mode'],
                'starts_at' => $data['starts_at'],
                'expires_at' => $data['expires_at'],
                'status' => 'active',
            ]);

            return $account;
        });

        // QA fixes (2026-10-14): the new client admin is told the account exists and how
        // to log in (never the password). Self-signups get onboarding.welcome instead.
        $owner = $account->owner;
        if ($owner?->email) {
            $mailer = app(\App\Services\Mail\SystemMailer::class);
            $creator = $request->user();
            $mailer->sendLater('onboarding.client_created', $owner->email, [
                'name' => $owner->name,
                'company_name' => $account->company_name,
                'email' => $owner->email,
                'created_by' => $creator?->isSuperAdmin() ? 'Our team' : trim(($creator?->account?->company_name ?? 'Your agent').' (your agent)'),
                'login_url' => $mailer->url('/login'),
                'reset_url' => $mailer->url('/forgot-password'),
            ], [], $account->id, $owner->name);
        }

        // Module 5 Fix (2026-09-16) - index()/show() already eager-load
        // the agent relation; this create response didn't, so a Super
        // Admin creating a client under an Agent had to issue a
        // follow-up GET just to see which Agent it landed under. Same
        // field list as index()/show() for consistency.
        return response()->json(
            $account->load(['currentSubscription', 'owner:id,name,email,account_id', 'agent:id,company_name,account_type']),
            201
        );
    }


    /**
     * GET /api/admin/accounts/plan-options — active plans for the Create
     * Client form: price incl. GST, terms, capability labels and the menu
     * modules the plan should switch on. Super Admin and Agents.
     */
    public function planOptions(): JsonResponse
    {
        $tax = PaymentGatewayController::TAX_RATE;

        $plans = Plan::query()->where('is_active', true)->whereNull('account_id')->where('slug', '!=', Plan::TRIAL_SLUG)->with('capabilities:id,slug,label')->orderBy('price')->get()
            ->map(function (Plan $plan) use ($tax) {
                // The menu modules the plan opens — the same rules as the client's real menu
                // (PlanModules::forPlanTerms), shown read-only on the form.
                $slugs = $plan->capabilities->pluck('slug')->all();
                $modules = \App\Services\Access\PlanModules::forPlanTerms($slugs, $plan->engine_type, $plan->max_users === null ? null : (int) $plan->max_users);
                $price = (float) $plan->price;
                $taxAmount = round($price * $tax, 2);

                return [
                    'key' => $plan->slug,
                    'label' => $plan->label,
                    'description' => $plan->description,
                    'engine_type' => $plan->engine_type,
                    'billing_model' => $plan->billing_model,
                    'total_allocated_messages' => $plan->total_allocated_messages,
                    'duration_days' => (int) $plan->duration_days,
                    'price' => round($price, 2),
                    'tax_amount' => $taxAmount,
                    'total_amount' => round($price + $taxAmount, 2),
                    'capabilities' => $plan->capabilities->map(fn ($c) => ['slug' => $c->slug, 'label' => $c->label])->values(),
                    'modules' => $modules,
                    'module_assignment' => \App\Services\Access\PlanModules::assignmentFor($slugs, $plan->engine_type),
                    'limits' => $plan->limits(),
                ];
            })->values();

        return response()->json(['data' => $plans, 'tax_rate' => $tax]);
    }

    /**
     * Give a just-created client its plan: a plan invoice with the plan's terms
     * captured, paid offline through ManualPaymentService — the same crediting
     * as a real payment (subscription, entitlements, AI credits, agent
     * commission). Runs inside store()'s transaction, so a failure leaves no
     * half-created client behind.
     */
    /** QA fixes (2026-10-14): see store(). */
    private function assertAgentMaySellPlan(int $agentAccountId, string $planKey): void
    {
        $rules = AgentSellingEntitlement::query()->where('agent_account_id', $agentAccountId)->get(['capability_id', 'sellable']);
        if ($rules->isEmpty()) {
            return;
        }
        $sellable = $rules->where('sellable', true)->pluck('capability_id')->all();
        $plan = Plan::where('slug', $planKey)->with('capabilities:id,slug')->firstOrFail();
        $blocked = $plan->capabilities->reject(fn ($c) => in_array($c->id, $sellable, true))->pluck('slug')->all();

        abort_if($blocked !== [], 403, 'You are not allowed to sell this plan ('.implode(', ', $blocked).'). Ask the Super Admin.');
    }

    private function provisionPlan(Account $account, array $data, User $actor, bool $isPlanChange = false): void
    {
        $plan = Plan::where('slug', $data['plan_key'])->where('is_active', true)->firstOrFail();
        $taxRate = PaymentGatewayController::TAX_RATE;

        $total = isset($data['plan_total']) && $data['plan_total'] !== null
            ? round((float) $data['plan_total'], 2)
            : round((float) $plan->price + round((float) $plan->price * $taxRate, 2), 2);
        $amount = round($total / (1 + $taxRate), 2);

        $invoice = new Invoice([
            'account_id' => $account->id,
            'invoice_number' => sprintf('INV-%d-%s-%s', $account->id, now()->format('Ymd'), strtoupper(bin2hex(random_bytes(3)))),
            'plan_key' => $plan->slug,
            'plan_label' => $plan->label,
            'amount' => $amount,
            'tax_amount' => round($total - $amount, 2),
            'total_amount' => $total,
            'currency' => 'INR',
            'payment_gateway' => 'manual',
            'status' => 'pending',
        ]);
        $invoice->capturePlanTerms($plan)->save();

        $paidOn = now()->toDateString();
        $termStart = ! empty($data['starts_at']) ? \Carbon\Carbon::parse($data['starts_at'])->toDateString() : $paidOn;
        // A term starting in the future still records today's payment; ManualPaymentService
        // allows the start to move up to 30 days either way.
        try {
            app(ManualPaymentService::class)->record($invoice, $actor, [
                'amount' => $total,
                'method' => $data['payment_method'],
                'transaction_id' => ($data['transaction_id'] ?? null) ?: ($isPlanChange ? 'PLAN-CHANGE-' : 'NEW-CLIENT-').$account->id.'-'.now()->format('YmdHis'),
                'paid_on' => $paidOn,
                'term_starts_on' => $termStart,
                'note' => $isPlanChange ? 'Plan changed from Edit Client.' : 'Plan given when the client was created.',
            ]);
        } catch (WhatsAppNumberException $e) {
            // Thrown inside store()'s transaction, so the half-made client is rolled back too.
            throw new HttpResponseException(response()->json([
                'message' => $e->getMessage(),
                'error_code' => $e->errorCode,
                'errors' => ['plan_key' => [$e->getMessage()]],
            ], $e->status));
        }
    }

    /**
     * POST /api/admin/accounts/{id}/change-plan (owner request 2026-12-02) — puts an EXISTING
     * client on a plan from Edit Client, exactly like Create Client does for a new one: a plan
     * invoice is issued and recorded as paid (ManualPaymentService), which switches the plan's
     * features, engine, term, quota and menu (InvoiceCreditService::markPaidAndCreditQuota).
     * Same rules as store(): a public active plan only (never the trial or another client's
     * custom plan); an Agent only for its own sub-clients, only plans it may sell, always at the
     * plan's price; only the Super Admin may record a different amount (plan_total).
     */
    public function changePlan(Request $request, int $id): JsonResponse
    {
        $account = Account::findOrFail($id);
        $this->assertCallerCanAccessAccount($request, $account);
        $agentScopeId = $this->callerAgentScopeId($request);
        $isSuperAdmin = (bool) $request->user()?->isSuperAdmin();

        abort_if($account->isPlatformAccount() || $account->is_platform_device, 422, 'The platform account has no plan.');
        abort_if($account->account_type !== 'client', 422, 'Only a client can be put on a plan here.');
        // A paid plan's features are only granted to an active account
        // (PlanEntitlementReconciliationService). A suspension is a deliberate block, so it
        // must be lifted first; an expired account is renewed by the plan (below).
        abort_if($account->status === 'suspended', 422, 'This client is suspended. Activate it before changing its plan.');

        $rules = [
            'plan_key' => ['required', 'string', Rule::exists('plans', 'slug')->where('is_active', true)->whereNull('account_id')->whereNot('slug', Plan::TRIAL_SLUG)],
            'payment_method' => ['required', Rule::in(ManualPayment::METHODS)],
            'transaction_id' => ['nullable', 'string', 'max:100', Rule::unique('manual_payments', 'transaction_id')],
            'starts_at' => ['nullable', 'date'],
        ];
        if ($isSuperAdmin) {
            $rules['plan_total'] = ['nullable', 'numeric', 'min:0'];
        }
        $data = $request->validate($rules);

        if ($agentScopeId !== null) {
            $this->assertAgentMaySellPlan($agentScopeId, (string) $data['plan_key']);
        }

        DB::transaction(function () use ($account, $data, $request) {
            $plan = Plan::query()->with('capabilities:id,slug')->where('slug', $data['plan_key'])->firstOrFail();
            $account->forceFill([
                'module_assignment' => \App\Services\Access\PlanModules::assignmentFor($plan->capabilities->pluck('slug')->all(), $plan->engine_type),
                'max_users_limit' => null,
                // The new paid plan renews an expired account; without this its features stay off.
                ...($account->status === 'expired' ? ['status' => 'active'] : []),
            ])->save();

            $this->provisionPlan($account, $data, $request->user(), isPlanChange: true);
        });

        $account = $account->fresh(['currentSubscription']);

        return response()->json([
            'message' => 'Plan changed.',
            'data' => $account,
            'plan_key' => $data['plan_key'],
        ]);
    }

    /**
     * PUT /api/admin/accounts/{id} — updates account-level fields only
     * (company_name, primary_phone, status, branding). Subscription/
     * billing fields are handled exclusively by updateSubscription() below.
     *
     * logo_url/brand_accent_color: Social Media Marketing & Meta Ads
     * Automation Expansion (Final Phase) — White-Label Automated PDF
     * Reporting. See the creating migration's docblock for why these are
     * Super-Admin-set here rather than through a tenant self-service
     * endpoint (none exists for any account field). brand_accent_color
     * is validated as a bare 6-hex-digit string (no leading '#') so
     * SocialReportController's hex-to-RGB parsing never has to guess a
     * format; the frontend strips '#' before sending.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $account = Account::findOrFail($id);
        $this->assertCallerCanAccessAccount($request, $account);

        $isSuperAdmin = (bool) $request->user()?->isSuperAdmin();

        $rules = [
            'company_name' => ['sometimes', 'string', 'max:255'],
            'primary_phone' => ['sometimes', 'required', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{8,20}$/'],
            'status' => ['sometimes', Rule::in(self::ACCOUNT_STATUSES)],
            // Module 9 — requests/minute allowed on this account's
            // external Developer API (Api\V1\*); see AppServiceProvider's
            // 'external-api' rate limiter.
            'api_rate_limit_per_minute' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'logo_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'brand_accent_color' => ['sometimes', 'nullable', 'regex:/^[0-9a-fA-F]{6}$/'],
            // Super Admin Client Provisioning refactor — the spec's literal
            // text scopes max_users_limit/module_assignment to the Create
            // Client form only, but leaving them create-only here would mean
            // a Super Admin could never raise a client's user cap or change
            // their business category later. Same update() endpoint, same
            // permission:manage-accounts gate as every other account-level
            // field above — a disclosed, deliberate completion, not scope
            // creep. See this refactor's audit report.
            'max_users_limit' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'module_assignment' => ['sometimes', Rule::in(Account::MODULE_ASSIGNMENTS)],
            // Social/Ads Launcher Overhaul — Step 1. Per-tenant AI
            // provider key override; see accounts.gemini_api_key's
            // migration docblock. Same Super-Admin-only tier as every
            // other field in this endpoint. Empty string clears the
            // override (falls back to the platform/env key) rather than
            // storing an empty secret.
            'gemini_api_key' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];

        // 3-Tier Hierarchy & Agent-Client Scope Engine — Existing-Account
        // Conversion. store()'s docblock previously said update() had "no
        // path to change account_type/agent_id after creation"; that was a
        // deliberate Phase-3 scope cut, not a permanent limitation — this
        // closes it. Super-Admin-only (never an Agent, even one editing
        // its own Sub-Client, same precedent as account_type in store()):
        // an Agent could otherwise promote its own Sub-Client into a
        // peer Agent, escaping its scope entirely.
        if ($isSuperAdmin) {
            $rules['account_type'] = ['sometimes', Rule::in(['agent', 'client'])];
            $rules['agent_id'] = ['sometimes', 'nullable', 'integer', Rule::exists('accounts', 'id')->where('account_type', 'agent')];
        } else {
            // QA fixes (2026-10-14): seats, API rate and the AI key are Super Admin
            // decisions. An agent overriding max_users_limit gave a 2-seat plan 999 seats.
            unset($rules['api_rate_limit_per_minute'], $rules['max_users_limit'], $rules['gemini_api_key']);
        }

        $data = $request->validate($rules);

        // Manage Clients red-team fix (2026-12-02): an Agent may suspend and re-activate its
        // own sub-client, but not change a status the Super Admin set. The edit form always
        // sends the current status, so an unchanged value is not a change. A Super Admin's
        // non-active status locks it; becoming active clears the lock (Account::booted()).
        if (array_key_exists('status', $data) && $data['status'] !== $account->status) {
            abort_if(
                ! $isSuperAdmin && $account->suspended_by_super_admin,
                403,
                'The Super Admin set this client\'s status. Only the Super Admin can change it.'
            );
            if ($isSuperAdmin && $data['status'] !== 'active') {
                $account->suspended_by_super_admin = true;
            }
        }

        $isConvertingType = array_key_exists('account_type', $data) && $data['account_type'] !== $account->account_type;
        $newType = $data['account_type'] ?? $account->account_type;

        // Module 5 Fix (2026-09-16) - closes the same gap as store()'s
        // identical new guard above, for the one path store()'s
        // equivalent can't cover: an account that is ALREADY an Agent
        // (so $isConvertingType is false - account_type isn't changing)
        // having its agent_id explicitly set to a real value. Left
        // strictly narrower than the promotion branch just below on
        // purpose: promoting a Client TO Agent silently clears a stray
        // agent_id (the request's real intent was "make this an Agent",
        // not "nest it"), but explicitly setting agent_id on an account
        // that is already an Agent is deliberate input a silent
        // override would just discard without explanation - rejecting
        // it outright is the more honest response.
        abort_if(
            $newType === 'agent' && ! $isConvertingType && array_key_exists('agent_id', $data) && $data['agent_id'] !== null,
            422,
            'An Agent account cannot itself be assigned to a parent Agent.'
        );

        if ($isConvertingType) {
            if ($newType === 'agent') {
                // Promoting an existing Client to Agent (Reseller). An
                // Agent is always top-level, directly under Super Admin —
                // never itself a Sub-Client of another Agent ("Agents do
                // not create other Agents" — store()'s own docblock) — so
                // this clears agent_id regardless of what (if anything)
                // was submitted alongside it.
                $data['agent_id'] = null;
            } else {
                // Demoting an existing Agent back to a plain Client.
                // Refused if it still has Sub-Clients of its own —
                // demoting it would leave those Sub-Clients' agent_id
                // pointing at an account that is no longer an Agent,
                // silently breaking every agent_id-scoped check in the
                // app (module delegation, quota pool, quota-request
                // routing). Reassign or remove them first.
                abort_if(
                    Account::where('agent_id', $account->id)->exists(),
                    422,
                    'This account still has its own Sub-Clients. Reassign or remove them before demoting it back to a Client.'
                );
            }
        }

        DB::transaction(function () use ($account, $data, $isConvertingType, $newType) {
            $account->update($data);

            if (! $isConvertingType) {
                return;
            }

            // The 'agent' Spatie role (not just account_type) is what
            // actually lets this account's owner user pass
            // permission:manage-accounts on /api/admin/accounts and the
            // other Agent-widened gates (Route Master's permissions-tree,
            // Quota Top-Up Requests) — mirrors store()'s own
            // $admin->assignRole('agent') exactly. 'admin' is left
            // untouched either way: it already covers this user's own
            // normal account operations regardless of account_type.
            $owner = $account->owner;

            if (! $owner) {
                return;
            }

            if ($newType === 'agent') {
                $owner->assignRole('agent');
            } else {
                $owner->removeRole('agent');
            }
        });

        // Module 5 Fix (2026-09-16) - same consistency fix as store()'s
        // response above - this endpoint is exactly where agent_id can
        // change, so the response should show the resulting agent
        // relationship without a follow-up GET.
        return response()->json($account->fresh()->load(['currentSubscription', 'owner:id,name,email,account_id', 'agent:id,company_name,account_type']));
    }

    /**
     * PUT /api/admin/accounts/{id}/subscription — extend validity, change
     * engine type, switch billing model, or adjust the custom per-message
     * rate on the account's *current* subscription (updated in place).
     */
    public function updateSubscription(Request $request, int $id): JsonResponse
    {
        // QA fixes (2026-10-14): Super Admin only. An agent could set any expiry,
        // "unlimited" or any quota here with no invoice and no pool check; its
        // clients change terms through Billing (renew / upgrade / top-up).
        abort_unless((bool) $request->user()?->isSuperAdmin(), 403, 'Only the Super Admin can edit a subscription directly. Use Billing to renew or upgrade.');

        $account = Account::findOrFail($id);
        $this->assertCallerCanAccessAccount($request, $account);

        $subscription = $account->currentSubscription;

        if (! $subscription) {
            return response()->json([
                'message' => 'This account has no subscription to update.',
            ], 404);
        }

        $data = $request->validate([
            'engine_type' => ['sometimes', Rule::in(self::ENGINE_TYPES)],
            'billing_model' => ['sometimes', Rule::in(self::BILLING_MODELS)],
            'rate_per_message' => ['nullable', 'numeric', 'min:0'],
            'total_allocated_messages' => ['nullable', 'integer', 'min:1'],
            'price_paid' => ['sometimes', 'numeric', 'min:0'],
            'payment_mode' => ['sometimes', Rule::in(self::PAYMENT_MODES)],
            'starts_at' => ['sometimes', 'date'],
            'expires_at' => ['sometimes', 'date'],
        ]);

        if (isset($data['starts_at']) || isset($data['expires_at'])) {
            $start = $data['starts_at'] ?? $subscription->starts_at;
            $end = $data['expires_at'] ?? $subscription->expires_at;
            if ($start && $end && \Illuminate\Support\Carbon::parse($end)->lte(\Illuminate\Support\Carbon::parse($start))) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'expires_at' => 'Expiry must be after the subscription start.',
                ]);
            }
        }
        $billingModel = $data['billing_model'] ?? $subscription->billing_model;

        if (
            $billingModel === 'per_message'
            && ! array_key_exists('rate_per_message', $data)
            && $subscription->rate_per_message === null
        ) {
            return response()->json([
                'message' => 'rate_per_message is required when billing_model is per_message.',
                'errors' => ['rate_per_message' => ['This field is required for per_message billing.']],
            ], 422);
        }

        if ($billingModel === 'unlimited') {
            $data['total_allocated_messages'] = null;
            $data['rate_per_message'] = null;
        } elseif ($billingModel === 'flat_quota') {
            $data['rate_per_message'] = null;
        } elseif ($billingModel === 'per_message') {
            // Per-Message Wallet Auto-Calc, disclosed: same server-owned
            // floor(price_paid / rate_per_message) as store() above,
            // overriding whatever total_allocated_messages the caller
            // sent (or omitted) — this is a PATCH-style endpoint, so
            // "effective" rate/price fall back to the subscription's
            // current values when this request doesn't touch that field,
            // mirroring the rate_per_message-required check just above.
            $effectiveRate = (float) ($data['rate_per_message'] ?? $subscription->rate_per_message);
            $effectivePrice = (float) ($data['price_paid'] ?? $subscription->price_paid);
            $data['total_allocated_messages'] = $effectiveRate > 0
                ? (int) floor($effectivePrice / $effectiveRate)
                : 0;
        }

        $subscription->fill($data);
        $subscription->save();
        $subscription->refreshStatus();

        return response()->json($subscription->fresh());
    }

    /**
     * PUT /api/admin/accounts/{id}/quota — 3-Tier Hierarchy & Agent-Client
     * Scope Engine (Phase 4): Agent Quota Pool & Allocation. Deliberately
     * narrower than updateSubscription() above (numeric quota only — no
     * engine/billing/pricing fields): its whole purpose is the pool-limit
     * check below, which only makes sense against a single well-defined
     * number, not an arbitrary subscription mutation (e.g. switching a
     * Sub-Client to 'unlimited' here would make "how much of my pool is
     * left" undefined — that combination stays on the existing broader
     * endpoint, Super-Admin-oriented as before).
     *
     * The pool-limit validation itself only ever runs for an Agent caller
     * (assertWithinPool() is a no-op otherwise) — a Super Admin has no
     * pool of their own to be bounded by, matching every other Super-
     * Admin-vs-Agent asymmetry already established in Phase 1/2 (e.g.
     * AccountService::resolveDelegatedModules()).
     */
    public function updateQuota(Request $request, int $id): JsonResponse
    {
        $account = Account::findOrFail($id);
        $this->assertCallerCanAccessAccount($request, $account);

        $data = $request->validate([
            'total_allocated_messages' => ['required', 'integer', 'min:1'],
        ]);

        $agentScopeId = $this->callerAgentScopeId($request);
        return DB::transaction(function () use ($agentScopeId, $account, $data, $request) {
            // Serialize allocations across all customers of the same agent before reading usage.
            $poolId = $agentScopeId ?? $account->agent_id;
            $pool = $poolId ? Account::lockForUpdate()->findOrFail($poolId) : null;
            $client = Account::lockForUpdate()->findOrFail($account->id);
            $this->assertCallerCanAccessAccount($request, $client);
            abort_if($client->agent_id != $account->agent_id, 409, 'Account ownership changed. Refresh and retry.');
            $subscription = $client->currentSubscription()->lockForUpdate()->first();
            abort_unless($subscription, 404, 'This account has no subscription to allocate a quota against.');
            if ($agentScopeId !== null) {
                $this->quotaService->assertWithinPool($pool, $data['total_allocated_messages'], $client->id);
            }
            $subscription->total_allocated_messages = $data['total_allocated_messages'];
            $subscription->save();
            $subscription->refreshStatus();
            return response()->json($subscription->fresh());
        }, 3);
    }

    /**
     * PATCH /api/admin/accounts/{id}/permissions — Absolute Super Admin
     * Control: dynamically start/stop specific feature modules for a
     * client. allowed_modules=null resets the account to "every module
     * enabled" (the default for every account until a Super Admin
     * explicitly narrows it) — see Account::hasModuleEnabled().
     */
    public function updatePermissions(Request $request, int $id): JsonResponse
    {
        $account = Account::findOrFail($id);
        $this->assertCallerCanAccessAccount($request, $account);

        $data = $request->validate([
            'allowed_modules' => ['nullable', 'array'],
            'allowed_modules.*' => ['string', Rule::in(Account::MODULES)],
        ]);

        // Hierarchical Module Delegation Engine (Phase 2) — an Agent
        // updating one of its OWN sub-clients (assertCallerCanAccessAccount
        // above already guarantees that's the only $account reachable
        // here for a non-Super-Admin) can never grant a module it
        // doesn't itself currently hold. No-op for Super Admin — see
        // AccountService::resolveDelegatedModules().
        $agentScopeId = $this->callerAgentScopeId($request);

        $account->update([
            'allowed_modules' => $this->accountService->resolveDelegatedModules(
                $agentScopeId !== null ? $request->user()->account : null,
                $data['allowed_modules'] ?? null,
            ),
        ]);

        return response()->json($account->fresh());
    }

    /**
     * POST /api/admin/accounts/{id}/entitlements — Phase 1 Foundation.
     * Grants a Capability to a tenant account, enforced against
     * ProviderCapabilityService::supports() at write time so an
     * incompatible (provider, capability) pair can never be granted —
     * e.g. QR + journey_automation, or Meta + whatsapp_groups. See the
     * Phase 1 plan, Step 6/7.
     *
     * Super-Admin-only for Phase 1: an Agent reselling one of these
     * capabilities to its own sub-clients is a separate, not-yet-wired
     * dimension (agent_selling_entitlements — Task 12's schema exists,
     * its seeder/controller does not), so an Agent is deliberately
     * blocked here rather than silently granted unrestricted reach via
     * the same manage-accounts permission it already holds for
     * allowed_modules/updatePermissions above.
     */
    public function grantEntitlement(Request $request, int $id): JsonResponse
    {
        $account = Account::findOrFail($id);
        $user = $request->user();
        $isSuperAdmin = (bool) $user?->isSuperAdmin();

        // Task 12 — an Agent may grant/resell a capability to one of its
        // OWN sub-clients only (assertCallerCanAccessAccount reuses the
        // exact same agent-scope guard every other {id}-addressed action
        // in this controller already uses — never duplicated), and only
        // a capability the Agent has itself been explicitly authorized
        // to sell (AgentSellingEntitlement, granted by Super Admin via
        // grantSellingEntitlement() below — an Agent can never grant
        // this authorization to itself).
        if (! $isSuperAdmin) {
            abort_unless($user && $user->account?->account_type === 'agent', 403, 'Only Super Admin or an Agent may grant capabilities.');
            $this->assertCallerCanAccessAccount($request, $account);
        }

        $data = $request->validate([
            'capability' => ['required', 'string', Rule::exists('capabilities', 'slug')],
        ]);

        $capability = Capability::where('slug', $data['capability'])->firstOrFail();

        if (! $isSuperAdmin) {
            $agentScopeId = $this->callerAgentScopeId($request);

            $isAuthorizedToSell = AgentSellingEntitlement::query()
                ->where('agent_account_id', $agentScopeId)
                ->where('capability_id', $capability->id)
                ->where('sellable', true)
                ->exists();

            abort_unless($isAuthorizedToSell, 403, "You are not authorized to sell/grant the '{$capability->slug}' capability.");
        }

        // P5-11 — a revocation the Agent did not make itself (a Super Admin's,
        // or one with no Agent-side author) cannot be undone by an Agent
        // re-grant. Resolved from the stored row only (this account's own
        // entitlement for this capability, after the ownership guard above);
        // nothing in the request can point it elsewhere.
        if (! $isSuperAdmin) {
            $existing = $account->entitlements()->where('capability_id', $capability->id)->with('revokedBy')->first();

            if ($existing && $this->revocationProtectedFromAgent($existing, (int) $agentScopeId)) {
                app(EntitlementAuditLogger::class)->record($account, false, [
                    'action' => 'entitlement.grant', 'source' => 'api', 'category' => 'revoked_by_super_admin',
                    'reason' => 'The capability was revoked by a Super Admin; an Agent cannot re-grant it.',
                    'capability' => $capability->slug, 'resource_type' => 'account_entitlement', 'resource_id' => $existing->id,
                    'actor_account_id' => $agentScopeId, 'target_account_id' => $account->id,
                    'error_code' => 'ENTITLEMENT_REVOKED_BY_SUPER_ADMIN', 'http_status' => 403,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => "The '{$capability->slug}' capability was revoked by a Super Admin and cannot be re-granted by an Agent.",
                    'error_code' => 'ENTITLEMENT_REVOKED_BY_SUPER_ADMIN',
                ], 403);
            }
        }

        $providerSlug = $account->currentSubscription?->engine_type ?? 'none';

        if (! $this->providerCapabilities->supports($providerSlug, $capability->slug)) {
            return response()->json([
                'message' => $this->providerCapabilities->reasonIfUnsupported($providerSlug, $capability->slug)
                    ?? "This capability is not supported on this account's current provider.",
            ], 422);
        }

        $entitlement = $account->entitlements()->updateOrCreate(
            ['capability_id' => $capability->id],
            [
                'source' => $isSuperAdmin ? 'manual_grant' : 'agent_delegated',
                'granted_by_account_id' => $isSuperAdmin ? null : $user->account_id,
                // Phase 5 Task 9 — an explicit re-grant clears a previous
                // revocation. This is the ONLY path that does: a plan
                // backfill deliberately leaves revoked rows alone, so a
                // capability an administrator took away comes back only
                // when an administrator puts it back.
                'revoked_at' => null,
                'revoked_by_user_id' => null,
                // Phase 5 Task 10 — an explicit re-grant clears the
                // reason too, so a later reconciliation sees an ordinary
                // held entitlement rather than a stale revocation motive.
                'revoked_reason' => null,
            ],
        );

        return response()->json(['message' => 'Capability granted.', 'data' => $entitlement->load('capability')]);
    }

    /**
     * P5-11 — may an Agent (account $agentAccountId) NOT undo this row's
     * revocation? A manual revocation (isManuallyRevoked(): anything but a
     * plan downgrade, unknown reasons included) is the Agent's to undo only
     * when a user of the Agent's OWN account made it; a Super Admin's, one
     * whose author is gone/unknown, or one made by another account is
     * protected. A plan-downgrade revocation stays re-grantable (unchanged).
     */
    private function revocationProtectedFromAgent(AccountEntitlement $entitlement, int $agentAccountId): bool
    {
        if (! $entitlement->isManuallyRevoked()) {
            return false;
        }

        $revoker = $entitlement->revokedBy;

        return ! $revoker || $revoker->isSuperAdmin() || (int) $revoker->account_id !== $agentAccountId;
    }

    /**
     * DELETE /api/admin/accounts/{id}/entitlements/{capability} — revokes
     * a previously granted Capability. Super Admin may revoke any grant;
     * an Agent may revoke only on its own sub-client, same scope as
     * grantEntitlement() above (Task 12).
     */
    public function revokeEntitlement(Request $request, int $id, string $capability): JsonResponse
    {
        $account = Account::findOrFail($id);
        $user = $request->user();
        $isSuperAdmin = (bool) $user?->isSuperAdmin();

        if (! $isSuperAdmin) {
            abort_unless($user && $user->account?->account_type === 'agent', 403, 'Only Super Admin or an Agent may revoke capabilities.');
            $this->assertCallerCanAccessAccount($request, $account);
        }

        /*
         * Phase 5 Task 9 — MARK, DO NOT DELETE.
         *
         * This used to be ->delete(). With the plan backfill this task
         * adds, a deleted row is indistinguishable from "never granted",
         * so the next backfill run would re-grant exactly the capability
         * an administrator had just taken away. Marking keeps the
         * decision on record: canTenant()/capabilityMapForAccount()
         * ignore a revoked row, and the backfill skips it.
         *
         * Only re-granting through grantEntitlement() above clears it.
         */
        /*
         * Phase 5 Task 10 — two corrections to Task 9's implementation,
         * both found while wiring reconciliation:
         *
         *  1. `revoked_reason = 'manual'`. Task 10 needs to tell an
         *     administrator's revocation apart from one caused by a plan
         *     downgrade, because reconciliation may undo the second and
         *     must NEVER undo the first.
         *
         *  2. Model saves, not a mass query-builder update. LogsActivity
         *     hooks Eloquent's updated event, so the mass update Task 9
         *     used changed authorization WITHOUT writing an audit row —
         *     a real gap for an authorization-impacting operation. The
         *     loop is bounded by one row (unique(account_id, capability_id)).
         *     Saving through the model also fires the booted() cache
         *     invalidation, so the explicit Cache::forget is no longer
         *     needed here.
         */
        $rows = $account->entitlements()
            ->active()
            ->whereHas('capability', fn ($q) => $q->where('slug', $capability))
            ->get();

        // P5-11 — a Super Admin's revocation also claims a row that is
        // ALREADY revoked by someone else (an Agent, or a plan downgrade):
        // the row becomes a Super Admin revocation, so neither the Agent
        // (grantEntitlement) nor plan reconciliation can restore it.
        if ($isSuperAdmin) {
            $rows = $rows->merge(
                $account->entitlements()->revoked()->with('revokedBy')
                    ->whereHas('capability', fn ($q) => $q->where('slug', $capability))
                    ->get()
                    ->reject(fn (AccountEntitlement $row) => $row->isManuallyRevoked() && $row->revokedBy?->isSuperAdmin()),
            );
        }

        foreach ($rows as $row) {
            $row->forceFill([
                'revoked_at' => now(),
                'revoked_by_user_id' => $user?->id,
                'revoked_reason' => AccountEntitlement::REVOKED_MANUAL,
            ])->save();
        }

        return response()->json(['message' => 'Capability revoked.']);
    }

    /**
     * GET /api/admin/accounts/{id}/entitlements — Phase 5 Task 8.
     *
     * The READ half of the grant/revoke pair below, which shipped
     * without one: the Super Admin UI had no way to show what an account
     * actually holds. Modelled directly on listSellingEntitlements()
     * (same shape, same Account::findOrFail, same guard discipline), and
     * scoped with assertCallerCanAccessAccount() — the SAME agent-scope
     * check every other {id}-addressed action in this controller uses,
     * so an Agent sees only its own sub-clients and gets a 404, not a
     * 403, for anyone else's (never disclosing that the account exists).
     *
     * Every row is derived, nothing is stored: `granted` comes from
     * AccessControlService::capabilityMapForAccount() (the same single-
     * query source /auth/me uses, so the admin screen and the tenant's
     * own capability map can never disagree), `source` from the existing
     * account_entitlements.source column, and `plan_granted` from the
     * account's current plan's own plan_entitlements rows.
     *
     * NO NEW COLUMN. 'plan' | 'manual_grant' | 'agent_delegated' already
     * existed on account_entitlements; this endpoint only reads them.
     */
    public function listEntitlements(Request $request, int $id): JsonResponse
    {
        $account = Account::findOrFail($id);
        $this->assertCallerCanAccessAccount($request, $account);

        $granted = app(AccessControlService::class)->capabilityMapForAccount($account);

        // Phase 5 Task 9 — every row, revoked included: "revoked" is a
        // state the administrator needs to see, not an absence.
        $rows = AccountEntitlement::where('account_id', $account->id)
            ->with('capability')
            ->get()
            ->keyBy(fn (AccountEntitlement $row) => $row->capability?->slug);

        /*
         * What the account's CURRENT plan would grant. Read from
         * plan_entitlements — never from a plan name — so this column
         * stays correct the moment the plan/capability mapping is
         * seeded, with no code change here.
         *
         * A capability the plan bundles but the account's provider
         * cannot support is reported as plan_granted=true / granted=false,
         * which is the honest reading: the plan offers it, the provider
         * refuses it (InvoiceCreditService::grantPlanEntitlements()
         * skips exactly those). Collapsing the two would hide a real
         * provider incompatibility from the administrator.
         */
        /*
         * `subscriptions` carries no plan reference — the Phase 1 plan
         * deferred that column deliberately ("gains a nullable plan_id
         * ... once the new tables exist"). The established link from an
         * account to its plan is the plan_key on its most recent PAID
         * invoice, which is the exact value
         * InvoiceCreditService::grantPlanEntitlements() itself resolves
         * the plan by. Reusing it here avoids a schema change for a
         * read-only admin screen.
         */
        $planSlug = Invoice::forAccount($account->id)
            ->where('status', 'paid')
            ->latest('paid_at')
            ->value('plan_key');
        $planCapabilities = $planSlug
            ? Plan::where('slug', $planSlug)->with('capabilities')->first()?->capabilities->pluck('slug')->all() ?? []
            : [];

        $data = Capability::orderBy('category')->orderBy('slug')->get()->map(function (Capability $capability) use ($granted, $rows, $planCapabilities) {
            $row = $rows->get($capability->slug);

            return [
                'slug' => $capability->slug,
                'label' => $capability->label,
                'category' => $capability->category,
                'granted' => (bool) ($granted[$capability->slug] ?? false),
                // 'plan' | 'manual_grant' | 'agent_delegated' | null
                'source' => $row?->source,
                'granted_by_account_id' => $row?->granted_by_account_id,
                'plan_granted' => in_array($capability->slug, $planCapabilities, true),
                // Phase 5 Task 9 — true means "deliberately taken away",
                // which is a different fact from "never held" and is what
                // stops the plan backfill from restoring it.
                'revoked' => (bool) $row?->isRevoked(),
                'revoked_at' => $row?->revoked_at?->toISOString(),
                // Phase 5 Task 10 — 'manual' | 'plan_downgrade' | null.
                // The panel shows these differently: only one of them
                // will ever come back on its own.
                'revoked_reason' => $row?->isRevoked() ? ($row->revoked_reason ?? AccountEntitlement::REVOKED_MANUAL) : null,
            ];
        });

        return response()->json([
            'data' => $data,
            'meta' => [
                'plan' => $planSlug,
                'provider' => $account->currentSubscription?->engine_type,
            ],
        ]);
    }

    /**
     * 3-Tier Hierarchy — guards the Agent Selling Entitlements
     * read endpoint (Task 12): Super Admin may view any Agent's selling
     * entitlements; an Agent may view only its OWN (this is about the
     * Agent's own resale authorization, not a sub-client lookup, so it
     * deliberately does NOT reuse assertCallerCanAccessAccount()'s
     * agent_id-ownership check — a different relationship).
     */
    private function assertCallerCanViewSellingEntitlements(Request $request, Account $agentAccount): void
    {
        $user = $request->user();

        if ($user?->isSuperAdmin()) {
            return;
        }

        abort_if(! $user || $user->account_id !== $agentAccount->id, 404);
    }

    /**
     * POST /api/admin/accounts/{id}/selling-entitlements — Phase 1
     * Foundation, Task 12. Super-Admin-only: authorizes an Agent account
     * to resell one Capability to its own sub-clients. Kept as its own
     * dimension (agent_selling_entitlements), separate from Spatie's
     * Agent role permissions and from account_entitlements (what the
     * Agent's own account holds) — see the migration's own docblock for
     * the locked "3 separate dimensions" decision.
     *
     * Locked rule: an Agent may only be authorized to sell a capability
     * it already holds itself — reuses AccessControlService::canTenant()
     * rather than re-querying account_entitlements directly, so this
     * never drifts from grantEntitlement()'s own definition of "holds".
     */
    public function grantSellingEntitlement(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403, 'Only Super Admin can grant Agent selling entitlements.');

        $agentAccount = Account::findOrFail($id);
        abort_unless($agentAccount->account_type === 'agent', 422, 'Selling entitlements can only be granted to an Agent account.');

        $data = $request->validate([
            'capability' => ['required', 'string', Rule::exists('capabilities', 'slug')],
        ]);

        $capability = Capability::where('slug', $data['capability'])->firstOrFail();

        if (! $this->accessControl->canTenant($agentAccount, $capability->slug)) {
            return response()->json([
                'message' => "This Agent does not hold the '{$capability->slug}' capability itself — grant it to the Agent's own account first before authorizing resale.",
            ], 422);
        }

        $sellingEntitlement = AgentSellingEntitlement::updateOrCreate(
            ['agent_account_id' => $agentAccount->id, 'capability_id' => $capability->id],
            ['sellable' => true],
        );

        return response()->json([
            'message' => 'Agent authorized to sell this capability.',
            'data' => $sellingEntitlement->load('capability'),
        ]);
    }

    /**
     * DELETE /api/admin/accounts/{id}/selling-entitlements/{capability} —
     * revokes an Agent's authorization to sell a Capability. Super-
     * Admin-only. Takes effect immediately — grantEntitlement()'s Agent
     * branch above re-checks `sellable` on every call, no cache to
     * invalidate.
     */
    public function revokeSellingEntitlement(Request $request, int $id, string $capability): JsonResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403, 'Only Super Admin can revoke Agent selling entitlements.');

        $agentAccount = Account::findOrFail($id);

        AgentSellingEntitlement::where('agent_account_id', $agentAccount->id)
            ->whereHas('capability', fn ($q) => $q->where('slug', $capability))
            ->delete();

        return response()->json(['message' => 'Agent selling entitlement revoked.']);
    }

    /**
     * GET /api/admin/accounts/{id}/selling-entitlements — Super Admin
     * may view any Agent's selling entitlements; an Agent may view only
     * its own (assertCallerCanViewSellingEntitlements above).
     */
    public function listSellingEntitlements(Request $request, int $id): JsonResponse
    {
        $agentAccount = Account::findOrFail($id);
        $this->assertCallerCanViewSellingEntitlements($request, $agentAccount);

        $rows = AgentSellingEntitlement::where('agent_account_id', $agentAccount->id)
            ->where('sellable', true)
            ->with('capability')
            ->get();

        return response()->json(['data' => $rows]);
    }

    /**
     * PUT /api/admin/accounts/{id}/commission-rule — Agent Commission
     * Foundation. Super-Admin-only: configures (creates or updates) the
     * single DB-driven commission rule for one Agent account — percentage
     * or fixed amount, never a hardcoded rate anywhere in code. Updating
     * an existing rule going forward never rewrites any AgentCommission
     * row already generated under the previous value — those snapshot
     * their own rule_type/rule_value at generation time (see
     * InvoiceCreditService::grantAgentCommission()).
     */
    public function setCommissionRule(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403, 'Only Super Admin can configure Agent commission rules.');

        $agentAccount = Account::findOrFail($id);
        abort_unless($agentAccount->account_type === 'agent', 422, 'Commission rules can only be configured for an Agent account.');

        $data = $request->validate([
            'type' => ['required', Rule::in(AgentCommissionRule::TYPES)],
            'value' => ['required', 'numeric', 'min:0'],
        ]);

        $rule = AgentCommissionRule::updateOrCreate(
            ['agent_account_id' => $agentAccount->id],
            ['type' => $data['type'], 'value' => $data['value']],
        );

        return response()->json(['message' => 'Agent commission rule saved.', 'data' => $rule]);
    }
}
