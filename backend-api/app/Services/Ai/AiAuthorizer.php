<?php

namespace App\Services\Ai;

use App\Models\Account;
use App\Models\User;
use App\Services\Access\AccessControlService;
use App\Services\Access\EntitlementAuditLogger;
use App\Services\Credits\CreditEntitlementService;
use Illuminate\Http\Request;

/**
 * Phase 8 AI foundation — the reusable AI authorization layer. It adds NO
 * new authorization model: every check is an existing predicate, in the
 * order the route chain already applies them
 * (auth → tenant.isolation → subscription → module → permission → capability):
 *
 *   1. authenticated, active user            (manual paths only)
 *   2. target account — same rules as TenantIsolationMiddleware:
 *        tenant user  → own account only (another id = cross-tenant)
 *        agent        → own account or an own sub-client
 *        Super Admin  → a SELECTED client is required here (the template draft
 *                       also has an account-less platform path); since
 *                       2026-10-13 checks 3–7 are skipped for them and their
 *                       use is never charged (owner rule: Super Admin is unlimited);
 *   3. account administratively active       (Account::isAdministrativelyActive)
 *   4. subscription current (not expired)    — the rule the AI side already
 *      uses (CreditEntitlementService): an exhausted MESSAGE quota does not
 *      switch AI off;
 *   5. the calling feature's module          (Account::hasModuleEnabled)
 *   6. the calling feature's permission      ($user->can — Spatie + Gate::before)
 *   7. the `ai` capability on the TARGET     (AccessControlService::canTenant)
 *
 * The Super Admin is NOT exempted from 3–5 and 7: like CRM
 * (EnsureCrmTargetAccount), an AI operation is authorized against the
 * target account's own entitlements. (Their permission bypass is the
 * existing Gate::before rule, unchanged.)
 *
 * Automated paths (journey runtime, jobs — no user) use forAccount(): the
 * same account checks 3–5 and 7, nothing skipped because of where the call
 * came from. The module/permission are the CALLING feature's (e.g.
 * 'chatbot' + 'manage-chatbot' for the Journey builder); AI access never
 * rides on a feature's own gate alone — `ai` is always checked too.
 *
 * Every decision is recorded through the existing EntitlementAuditLogger
 * (P5-8 trail, action "ai.authorize").
 */
class AiAuthorizer
{
    public const CAPABILITY = CreditEntitlementService::CAPABILITY; // 'ai' — one slug for AI everywhere

    public function __construct(
        private readonly AccessControlService $access,
        private readonly EntitlementAuditLogger $audit,
    ) {
    }

    /**
     * An HTTP request that already passed auth:sanctum + tenant.isolation:
     * the target is the account TenantIsolationMiddleware resolved (never a
     * body value).
     *
     * @throws AiException
     */
    public function forRequest(Request $request, string $module, ?string $permission, string $source = 'manual'): AiAuthorization
    {
        $target = $request->attributes->get('account_id');

        return $this->forUser($request->user(), $target === null ? null : (int) $target, $module, $permission, $source);
    }

    /** @throws AiException */
    /**
     * $requireCapability = false is for the basic writing helpers every client has (owner,
     * 2026-10-14: "AI se template / message likhwana har client ko"): template drafts, a message
     * draft on Send Notification, a CRM follow-up draft. They still need an active account and
     * plan, the module, the permission and credits (free daily allowance first, then the
     * wallet); only the plan's `ai` capability is not asked for. Journey AI, AI agents and Ads AI
     * keep requiring it.
     */
    public function forUser(?User $actor, ?int $targetAccountId, string $module, ?string $permission, string $source = 'manual', bool $requireCapability = true): AiAuthorization
    {
        if (! $actor || $actor->is_active === false) {
            throw AiException::unauthenticated();
        }

        $account = $this->resolveTarget($actor, $targetAccountId, $module, $permission, $source);

        // Owner rule (2026-10-13): the Super Admin has AI without limits -- the selected
        // account's AI capability, plan, module and credits never block them (and
        // MeteredAiService charges nothing for their use).
        if ($actor->isSuperAdmin()) {
            return new AiAuthorization($account, (int) $actor->id, $module, $permission, $source);
        }

        $this->assertAccount($account, $module, $source, $actor, $permission, function () use ($actor, $permission, $account, $module, $source) {
            if ($permission !== null && ! $actor->can($permission)) {
                $this->deny($account, 'missing_permission', AiException::permissionDenied(), $module, $permission, $source, $actor);
            }
        }, $requireCapability);

        return new AiAuthorization($account, (int) $actor->id, $module, $permission, $source, $requireCapability);
    }

    /**
     * No user (scheduler, queue, journey runtime). The account is the one
     * the automated path already resolved from its own data.
     *
     * @throws AiException
     */
    public function forAccount(Account $account, string $module, string $source = 'automation'): AiAuthorization
    {
        $account = Account::query()->findOrFail($account->id); // fresh state, never a stale instance

        $this->assertAccount($account, $module, $source, null, null, null);

        return new AiAuthorization($account, null, $module, null, $source);
    }

    /**
     * The public website assistant (owner request 2026-10-18): a visitor has no account, so the
     * call runs on WapHub's own Platform account and WapHub pays its own AI provider -- no tenant
     * plan, capability or credits are involved (none of a client's credits can be spent here).
     * Only WebsiteAssistant uses this; its endpoint is rate-limited and has a daily cap.
     */
    public function forWebsiteAssistant(Account $platform): AiAuthorization
    {
        return new AiAuthorization($platform, null, 'website_assistant', null, 'website_assistant', false);
    }

    private function resolveTarget(User $actor, ?int $targetAccountId, string $module, ?string $permission, string $source): Account
    {
        if ($actor->isSuperAdmin()) {
            // Owner rule (2026-10-13): with no client selected the Super Admin works on its
            // own Platform account (ResolvesTenantAccount::superAdminOwnAccount()).
            $targetAccountId ??= app(\App\Services\Crm\PlatformCrmAccount::class)->find()?->id;

            if ($targetAccountId === null) {
                $this->deny(null, 'unauthorized_target_account', AiException::targetAccountRequired(), $module, $permission, $source, $actor);
            }

            return Account::query()->find($targetAccountId)
                ?? $this->deny(null, 'unauthorized_target_account', AiException::targetAccountForbidden(), $module, $permission, $source, $actor, $targetAccountId);
        }

        $own = $actor->account_id === null ? null : (int) $actor->account_id;

        if ($own === null) {
            $this->deny(null, 'unauthorized_target_account', AiException::targetAccountForbidden(), $module, $permission, $source, $actor, $targetAccountId);
        }

        $targetAccountId ??= $own;
        $target = Account::query()->find($targetAccountId);

        $allowed = $target !== null && (
            (int) $target->id === $own
            // Agent: an own sub-client, exactly as TenantIsolationMiddleware allows.
            || ($actor->account?->account_type === 'agent' && (int) $target->agent_id === $own)
        );

        if (! $allowed) {
            $this->deny($actor->account, $target === null ? 'unauthorized_target_account' : 'cross_tenant', AiException::targetAccountForbidden(), $module, $permission, $source, $actor, $targetAccountId);
        }

        return $target;
    }

    /** Account-level checks, in route-chain order; $permissionCheck runs between module and capability. */
    private function assertAccount(Account $account, string $module, string $source, ?User $actor, ?string $permission, ?callable $permissionCheck, bool $requireCapability = true): void
    {
        if (! $account->isAdministrativelyActive()) {
            $this->deny($account, 'account_suspended', AiException::accountSuspended(), $module, $permission, $source, $actor);
        }

        $subscription = $account->currentSubscription;
        if ($subscription === null || ($subscription->expires_at !== null && ! $subscription->expires_at->isFuture())) {
            $this->deny($account, 'no_active_subscription', AiException::subscriptionInactive(), $module, $permission, $source, $actor);
        }

        $moduleDenial = $account->moduleDenial($module);
        if ($moduleDenial === 'disabled') {
            $this->deny($account, 'module_disabled', AiException::moduleDisabled(), $module, $permission, $source, $actor);
        }

        // Plan restructure (2026-10-15): the plan lacks the module's feature — a plan refusal (AI
        // missing too reads as the AI one below).
        if ($moduleDenial === 'not_in_plan' && (! $requireCapability || $this->access->canTenant($account, self::CAPABILITY))) {
            $this->deny($account, 'capability_not_entitled', AiException::featureNotInPlan(), $module, $permission, $source, $actor);
        }
        if ($moduleDenial === 'not_in_plan') {
            $this->deny($account, 'capability_not_entitled', AiException::capabilityUnavailable(), $module, $permission, $source, $actor);
        }

        if ($permissionCheck !== null) {
            $permissionCheck();
        }

        if ($requireCapability && ! $this->access->canTenant($account, self::CAPABILITY)) {
            $this->deny($account, 'capability_not_entitled', AiException::capabilityUnavailable(), $module, $permission, $source, $actor);
        }

        $this->audit->record($account, true, $this->auditFields('entitled', $module, $permission, $source, $actor, $account->id));
    }

    /** @return never */
    private function deny(?Account $account, string $category, AiException $e, string $module, ?string $permission, string $source, ?User $actor, ?int $targetAccountId = null): never
    {
        $this->audit->record($account, false, $this->auditFields($category, $module, $permission, $source, $actor, $targetAccountId ?? $account?->id) + [
            'error_code' => $e->errorCode,
            'http_status' => $e->httpStatus,
        ]);

        throw $e;
    }

    private function auditFields(string $category, string $module, ?string $permission, string $source, ?User $actor, ?int $targetAccountId): array
    {
        return [
            'action' => 'ai.authorize',
            'resource_type' => 'ai',
            'category' => $category,
            'capability' => self::CAPABILITY,
            'module' => $module,
            'permission' => $permission,
            'source' => $source,
            'actor_account_id' => $actor?->account_id === null ? null : (int) $actor->account_id,
            'target_account_id' => $targetAccountId,
        ];
    }
}
