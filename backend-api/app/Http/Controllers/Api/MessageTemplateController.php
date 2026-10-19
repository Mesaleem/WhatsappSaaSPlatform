<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\ScheduledMessage;
use App\Services\Scheduling\ScheduledMessageException;
use App\Services\Scheduling\ScheduledMessageService;
use Carbon\Carbon;
use App\Http\Requests\SendBulkTemplateMessageRequest;
use App\Http\Requests\SendTemplateMessageRequest;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\PaymentAlerts\PaymentAlertDispatcher;
use App\Services\Templates\BulkMessageCooldown;
use App\Services\Templates\BulkMessageDispatcher;
use App\Services\Templates\TemplateMessageDispatcher;
use App\Services\Templates\TemplateService;
use App\Services\WhatsApp\WhatsAppEngineFactory;
use App\Support\PhoneNumberNormalizer;
use App\Support\TemplateRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Dynamic Templates & Variables System -- Template Designer & Approval
 * Panel. index()/store()/update()/approve()/reject() are reachable by
 * Super Admin (platform-wide, unrestricted) AND, as of the Tiered
 * Template Approval Workflow for 3-Tier Hierarchy feature, by an Agent
 * (Reseller) -- scoped to their own account plus their own Sub-Clients
 * only, via assertAgentOwnsTemplate()/the Agent branches inside each
 * method below. Both are gated by the SAME permission:manage-templates
 * route group (routes/api.php, outside tenant.isolation -- a template
 * isn't tenant-scoped DATA, it's content one Super Admin or Agent
 * manages for the accounts they're allowed to reach), mirroring
 * AccountController's own Super-Admin-vs-Agent scoping pattern
 * (callerAgentScopeId() there / assertAgentOwnsTemplate() here) rather
 * than inventing a second route group.
 *
 * destroy() and test() are deliberately EXCLUDED from the Agent grant
 * despite sharing the same route-level permission -- see each method's
 * own docblock for why.
 *
 * available()/send() are the tenant-scoped actions here -- what a Client
 * Admin's Send Alert page (and, indirectly, the external
 * /v1/messages/send-template endpoint via TemplateMessageDispatcher) is
 * allowed to actually use -- so they alone use ResolvesTenantAccount and
 * sit behind permission:send-messages in routes/api.php, not
 * manage-templates. submitRequest() is the newest tenant-scoped action,
 * added by the Tiered Template Approval Workflow feature: a plain Client
 * Admin/User submitting their OWN template request (see its own
 * docblock).
 */
class MessageTemplateController extends Controller
{
    use ResolvesTenantAccount;

    public function __construct(
        private readonly TemplateService $templateService,
    ) {
    }

    /**
     * GET /api/message-templates -- every template this caller may see,
     * optionally filtered. Super Admin: everything, any status
     * (platform management view, unchanged). Agent: only templates for
     * their own account or one of their own Sub-Clients (Tiered Template
     * Approval Workflow) -- a plain Client/User can never reach this
     * route at all (manage-templates is seeded only onto super_admin and
     * agent, RolePermissionSeeder).
     */
    /**
     * 2026-10-19 — a Meta template: already submitted to / named on Meta, waiting for Meta, or owned
     * by a client whose plan runs on the official Meta API. Everything else is a QR template.
     */
    private static function metaTemplateScope($q): void
    {
        $q->whereNotNull('meta_template_name')
            ->orWhere('status', 'pending_meta_approval')
            ->orWhereHas('account.currentSubscription', fn ($s) => $s->where('engine_type', 'meta'));
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(MessageTemplate::STATUSES)],
            'account_id' => ['sometimes', 'nullable', 'integer', 'exists:accounts,id'],
            'search' => ['sometimes', 'string', 'max:255'],
            // 2026-10-19 (owner request): QR templates and Meta templates are listed apart.
            'engine' => ['sometimes', Rule::in(['qr', 'meta'])],
        ]);

        $user = $request->user();
        $agentAccount = $this->agentAccountOrNull($user);

        $templates = MessageTemplate::query()
            ->with('creator:id,name')
            ->when($agentAccount, function ($q) use ($agentAccount) {
                // Tiered Template Approval Workflow -- an Agent's own
                // account's templates (Rule 4) plus every Sub-Client's
                // (Rules 1/3), PLUS the platform's approved Global
                // Templates (account_id null) -- the only cross-account
                // templates. One OR-ed predicate in a single query, so
                // anything that pages/sorts afterwards sees both sets
                // together. Global templates are read-only here:
                // assertAgentOwnsTemplate() still 404s every Agent write
                // on a global row, and another Agent's tree's template
                // never appears.
                $q->where(function ($qq) use ($agentAccount) {
                    $qq->where('account_id', $agentAccount->id)
                        ->orWhereHas('account', fn ($qa) => $qa->where('agent_id', $agentAccount->id))
                        ->orWhere(fn ($qg) => $qg->whereNull('account_id')->where('status', 'approved'));
                });
            })
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(array_key_exists('account_id', $filters), fn ($q) => $q->where('account_id', $filters['account_id']))
            ->when(! empty($filters['search']), fn ($q) => $q->where('title', 'like', '%'.$filters['search'].'%'))
            ->when(($filters['engine'] ?? null) === 'meta', fn ($q) => $q->where(fn ($m) => self::metaTemplateScope($m)))
            ->when(($filters['engine'] ?? null) === 'qr', fn ($q) => $q->whereNot(fn ($m) => self::metaTemplateScope($m)))
            ->latest('id')
            ->get();

        // `is_global` lets the UI label shared templates and render them read-only; it is derived from
        // account_id (the existing ownership field), never stored or trusted from the client.
        $templates->each(fn (MessageTemplate $t) => $t->setAttribute('is_global', $t->account_id === null));
        // 2026-10-19: which kind each row is (same rule as the ?engine= filter).
        $metaIds = $templates->isEmpty() ? [] : MessageTemplate::query()->whereIn('id', $templates->modelKeys())->where(fn ($m) => self::metaTemplateScope($m))->pluck('id')->flip()->all();
        $templates->each(fn (MessageTemplate $t) => $t->setAttribute('engine', isset($metaIds[$t->id]) ? 'meta' : 'qr'));

        return response()->json(['data' => $templates]);
    }

    /**
     * GET /api/alerts/message-templates -- approved templates this tenant
     * may actually send. Tenant-scoped for every normal caller.
     *
     * [Bugfix, disclosed]: Super Admin sends through the reserved
     * platform-device account (see MessageTemplateController::test()'s
     * docblock and AdminDeviceSettingsPage), which is not a real tenant
     * that ever receives its own template submissions -- approvedFor()
     * scoped to that one account's id returned only platform-wide Global
     * templates (account_id null), so this dropdown showed "No approved
     * templates yet" even when every Agent's and Client's own approved
     * templates existed. Super Admin instead gets every approved
     * template platform-wide here, the same unscoped breadth index()
     * already gives Super Admin for the Template Manager (that method's
     * own docblock: "Super Admin: everything, any status") -- this is
     * just that same rule applied to the approved-only subset Send
     * Notification actually sends from.
     */
    public function available(Request $request): JsonResponse
    {
        $user = $request->user();
        $superAdmin = $user->isSuperAdmin();

        // [Feature, disclosed, Super-Admin only]: Super Admin sees every
        // account's approved templates here (the fix above), unlike every
        // other caller who only ever sees their own + Global -- so, for
        // Super Admin only, the Global/own ones (account_id null) sort
        // first, and `account` is eager-loaded to tag each one with the
        // owning client/agent's name (same 'Assigned To' convention
        // Template Manager's table already uses: account?.company_name,
        // 'Global (every client)' for account_id null). A plain tenant
        // already knows whose templates these are (their own + Global),
        // so account_name stays null for that branch rather than adding
        // a column nobody there needs.
        $templates = $superAdmin
            ? MessageTemplate::query()
                ->with('account:id,company_name')
                ->where('status', 'approved')
                ->orderByRaw('account_id IS NOT NULL') // NULL (Global/Super Admin's own) sorts first
                ->orderBy('title')
                ->get()
            : MessageTemplate::query()->approvedFor($this->resolveAccount($request)?->id)->orderBy('title')->get();

        return response()->json([
            'data' => $templates->map(fn (MessageTemplate $t) => [
                'id' => $t->id,
                // Developer API: exposed so the Send Alert page's own
                // Developer API Documentation box can show a real,
                // copyable template_code in its sample JSON payload for
                // POST /api/v1/send-message and /api/v1/messages/send-template.
                'template_code' => $t->template_code,
                'title' => $t->title,
                'industry_type' => $t->industry_type,
                'template_body' => $t->template_body,
                'variables' => $t->variableNames(),
                'variables_schema' => $t->effectiveVariablesSchema(),
                'account_name' => $superAdmin ? ($t->account?->company_name ?? 'Global (every client)') : null,
                // TEMP DIAGNOSTIC -- remove once account_name is confirmed working. Tells us exactly
                // what the server resolved for this request, since reading the code hasn't found the bug.
                '_debug' => [
                    'super_admin' => $superAdmin,
                    'user_id' => $user->id,
                    'account_id' => $t->account_id,
                    'account_loaded' => $t->relationLoaded('account'),
                    'account_company_name' => $t->account?->company_name,
                ],
            ]),
        ]);
    }

    /**
     * POST /api/alerts/send-template -- the Client Admin Dynamic Form
     * Engine's actual submit action (internal, Sanctum-authenticated
     * counterpart to the external Api\V1\TemplateMessageController).
     * Shares TemplateMessageDispatcher with that external endpoint so
     * approval/quota/variable-completeness rules can never drift between
     * the two entry points.
     */
    public function send(SendTemplateMessageRequest $request): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client/tenant account to send from (pass ?account_id=).');

        $data = $request->validated();

        try {
            $senderId = app(\App\Services\WhatsApp\SenderNumberResolver::class)->resolve(
                $account,
                isset($data['sender_number_id']) ? (int) $data['sender_number_id'] : null,
            );
        } catch (\App\Services\WhatsApp\SenderNumberException $e) {
            return response()->json(['message' => $e->getMessage(), 'error_code' => $e->errorCode], $e->status);
        }

        $sendAt = ScheduledMessageService::parseSendAt($data['scheduled_at'] ?? null);
        if ($sendAt !== null) {
            return $this->scheduleOne($account, ScheduledMessage::KIND_TEMPLATE_INDIVIDUAL, [
                'template_id' => (int) $data['template_id'],
                'recipient_phone' => $data['recipient_phone'],
                'variables' => $data['variables'] ?? [],
                'media_url' => $data['media_url'] ?? null,
                'sender_number_id' => $senderId,
            ], $sendAt);
        }

        $result = TemplateMessageDispatcher::dispatch(
            $account->id,
            $data['template_id'],
            $data['recipient_phone'],
            $data['variables'] ?? [],
            mediaUrl: $data['media_url'] ?? null,
            senderNumberId: $senderId,
        );

        return match ($result['status']) {
            'sent' => response()->json(['message' => 'Message sent.', 'rendered_message' => $result['rendered_message']]),
            'missing_variables' => response()->json(['message' => $result['message'], 'missing' => $result['missing']], 422),
            'not_found' => response()->json(['message' => $result['message']], 404),
            'disconnected' => response()->json(['message' => $result['message'], 'error_code' => 'WHATSAPP_DISCONNECTED'], 422),
            'quota_exhausted' => response()->json(['success' => false, 'message' => $result['message']], 402),
            default => response()->json(['message' => $result['message'] ?? 'Could not send this message.'], 422),
        };
    }

    /**
     * POST /api/alerts/send-template-bulk -- Anti-Spam Bulk Dispatch. The
     * Send Alert page's Individual tab calls this ONCE for a whole
     * comma-separated/CSV-loaded batch (`recipient_phones`: string[]),
     * instead of the old client-side loop that fired one /send-template
     * call per number in parallel (a burst of near-simultaneous sends is
     * exactly the fixed-cadence pattern anti-ban jitter exists to avoid).
     *
     * All batching/delay math (strictly 10 recipients per batch, a
     * randomized 60-120s pause between batches, a randomized 2-4s
     * per-message jitter within a batch) lives in
     * BulkMessageDispatcher::dispatch(), not here -- this method only
     * resolves the account/template and maps that dispatcher's result
     * onto this endpoint's JSON response. It never sends anything
     * itself and returns as soon as the jobs are written, without
     * waiting for any of them to run (see SendWhatsAppTemplateJob's own
     * docblock for why, and where per-recipient outcomes end up).
     *
     * Upfront template existence/approval check so a missing/unapproved
     * template_id fails this one request with a single 404 instead of
     * silently queuing N jobs that would each independently fail the
     * exact same way.
     */
    /** Stores one scheduled message and answers 202 with its id and time. */
    private function scheduleOne(Account $account, string $kind, array $payload, Carbon $sendAt): JsonResponse
    {
        try {
            $row = app(ScheduledMessageService::class)->schedule($account, $kind, $payload, $sendAt, 'web_template');
        } catch (ScheduledMessageException $e) {
            return response()->json(['message' => $e->getMessage(), 'error_code' => $e->errorCode], $e->status);
        }

        return response()->json([
            'message' => 'Message scheduled.',
            'scheduled' => ['id' => $row->id, 'send_at' => $row->send_at->toIso8601String()],
        ], 202);
    }

    public function sendBulk(SendBulkTemplateMessageRequest $request): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client/tenant account to send from (pass ?account_id=).');

        // Strict Bulk Messaging Limit & Tier-Based Cooldown -- checked
        // BEFORE anything else, so an account mid-cooldown is rejected
        // regardless of what else this request contains (a missing
        // template, say, would otherwise return a 404 that makes it
        // look like retrying with a different template_id might work).
        $cooldownRemaining = BulkMessageCooldown::remainingSeconds($account->id);

        if ($cooldownRemaining > 0) {
            return response()->json([
                'success' => false,
                'error_code' => 'BULK_COOLDOWN_ACTIVE',
                'message' => 'Bulk dispatch is on cooldown. Next bulk dispatch available in '.BulkMessageCooldown::formatRemaining($cooldownRemaining).'.',
                'cooldown_remaining_seconds' => $cooldownRemaining,
            ], 429);
        }

        $data = $request->validated();

        $template = MessageTemplate::query()->approvedFor($account->id)->find($data['template_id']);

        if (! $template) {
            return response()->json(['message' => 'This template does not exist, is not approved, or is not available to this account.'], 404);
        }

        // One sending number for the whole manual bulk list (the Batch section rotates across several numbers instead).
        try {
            $senderId = app(\App\Services\WhatsApp\SenderNumberResolver::class)->resolve(
                $account,
                isset($data['sender_number_id']) ? (int) $data['sender_number_id'] : null,
            );
        } catch (\App\Services\WhatsApp\SenderNumberException $e) {
            return response()->json(['message' => $e->getMessage(), 'error_code' => $e->errorCode], $e->status);
        }

        // Plan restructure (2026-10-15): a bulk template send is one broadcast of the plan's monthly allowance.
        app(\App\Services\Billing\PlanLimits::class)->consumeBroadcast($account, 'template_bulk', $request->user());

        $sendAt = ScheduledMessageService::parseSendAt($data['scheduled_at'] ?? null);
        if ($sendAt !== null) {
            $service = app(ScheduledMessageService::class);
            $scheduled = [];
            foreach (array_values($data['recipient_phones']) as $index => $phone) {
                try {
                    $row = $service->schedule(
                        $account,
                        ScheduledMessage::KIND_TEMPLATE_INDIVIDUAL,
                        ['template_id' => $template->id, 'recipient_phone' => (string) $phone, 'variables' => $data['variables'] ?? [], 'sender_number_id' => $senderId],
                        $sendAt->copy()->addSeconds($index * ScheduledMessageService::BULK_STAGGER_SECONDS),
                        'web_template',
                    );
                } catch (ScheduledMessageException $e) {
                    return response()->json(['message' => $e->getMessage(), 'error_code' => $e->errorCode], $e->status);
                }
                $scheduled[] = ['id' => $row->id, 'recipient_phone' => $row->payload['recipient_phone'], 'send_at' => $row->send_at->toIso8601String()];
            }

            return response()->json(['message' => 'Messages scheduled.', 'scheduled' => $scheduled], 202);
        }

        $result = BulkMessageDispatcher::dispatch(
            $account->id,
            $template->id,
            $data['recipient_phones'],
            $data['variables'] ?? [],
            $data['media_url'] ?? null,
            $senderId,
        );

        // Only a dispatch that actually used the full 150-recipient cap
        // starts the cooldown -- a smaller bulk send (e.g. 20 numbers)
        // does not. See BulkMessageCooldown's own docblock for why this
        // account's contact_groups module flag (not a "permission" of
        // that literal name -- there isn't one) decides the 4h-vs-6h
        // duration.
        if ($result['queued_count'] >= BulkMessageCooldown::MAX_RECIPIENTS_PER_BATCH) {
            BulkMessageCooldown::lock($account);
        }

        return response()->json([
            'message' => "{$result['queued_count']} message(s) queued with anti-spam delay protection.",
            'queued_count' => $result['queued_count'],
            'batch_count' => $result['batch_count'],
            'estimated_duration_seconds' => $result['estimated_duration_seconds'],
        ]);
    }

    /**
     * GET /api/alerts/bulk-cooldown-status -- lets the Send Alert page
     * show its cooldown countdown banner (and know whether to show the
     * "hits the 6-hour cooldown" Upgrade Plan CTA) BEFORE the user ever
     * attempts a send, not only after a blocked attempt. Read-only,
     * side-effect-free -- never itself starts or extends a cooldown
     * (only a completed 150-recipient sendBulk() dispatch does that).
     */
    public function bulkCooldownStatus(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client/tenant account first (pass ?account_id=).');

        $remaining = BulkMessageCooldown::remainingSeconds($account->id);

        return response()->json([
            'on_cooldown' => $remaining > 0,
            'cooldown_remaining_seconds' => $remaining,
        ]);
    }

    /**
     * POST /api/alerts/message-templates/request -- Tiered Template
     * Approval Workflow for 3-Tier Hierarchy, Rules 1 & 2. A plain
     * Client Admin/User submitting a NEW template request for their OWN
     * account (account_id is always the resolved tenant account, never
     * client-supplied -- same ResolvesTenantAccount pattern every other
     * tenant-scoped action in this codebase already uses). Initial
     * status is decided purely by that account's OWN agent_id via
     * TemplateService::resolveCreationStatus() -- a Sub-Client lands on
     * 'pending_agent_review' (routed to its Parent Agent), a direct
     * client on 'pending_admin_review' (routed straight to Super Admin).
     *
     * Super Admin and Agent users never call this endpoint (they author
     * directly via store() below, which is where Rule 4's "bypass the
     * queues" behavior lives) -- reachable only under permission:
     * send-messages, which manage-templates-holding roles don't need and
     * this route doesn't grant them anything extra even if they did
     * reach it (it would just create ANOTHER 'pending'/'pending_agent_
     * review' row for their own account, same as store() would for a
     * Super Admin).
     */
    public function submitRequest(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client/tenant account to submit this template request from (pass ?account_id=).');

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'industry_type' => ['nullable', 'string', 'max:100'],
            'template_body' => ['required', 'string', 'max:4000'],
            // Media Templates (QR/Baileys-only) -- lets a self-service
            // request (e.g. "send this bill as a PDF") specify a media
            // header the same way store() does for an Agent/Super-Admin-
            // authored template. Reviewed the same as the rest of the
            // request -- an Agent/Super Admin can still edit it before
            // approving via update() above.
            'header_type' => ['sometimes', 'string', Rule::in(MessageTemplate::HEADER_TYPES)],
            'header_media_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'url'],
            // QA fixes (2026-10-14): what Meta needs to review it (Meta accounts).
            'category' => ['sometimes', 'nullable', Rule::in(MessageTemplate::META_CATEGORIES)],
            'language' => ['sometimes', 'nullable', 'string', 'max:15', 'regex:/^[a-z]{2,3}(_[A-Z]{2})?$/'],
            ...$this->variablesSchemaRules(),
        ]);
        if ($account->currentSubscription?->engine_type !== 'meta') {
            unset($data['category'], $data['language']);
        } else {
            $data['category'] = $data['category'] ?? 'UTILITY';
            $data['language'] = $data['language'] ?? 'en_US';
        }

        // Phase 4 Task 8 -- the same component-structure invariant store()
        // and update() enforce. Applied here too so the rule holds on
        // EVERY write path into variables_schema, not only the two the
        // Template Manager UI uses; a self-service request never sets
        // these keys today, so nothing that used to be accepted stops
        // being accepted.
        $this->assertComponentStructure($data);

        // [Removed, disclosed]: this used to call
        // assertSingleApprovedTemplatePerAccount() here, blocking a new
        // request while an approved template was already live for this
        // account. Per explicit product decision, a client may now hold
        // several templates (e.g. one per use case) — 1-template-per-
        // client is no longer enforced anywhere in this controller.
        // Plan restructure (2026-10-15): the plan's template limit.
        app(\App\Services\Billing\PlanLimits::class)->assertCanAddTemplate($account, $request->user());

        $status = $this->templateService->resolveCreationStatus($request->user(), $account);

        $template = MessageTemplate::create([
            ...$data,
            'account_id' => $account->id,
            'status' => $status,
            'created_by' => $request->user()->id,
            // Developer API: unique `template_code` -- a self-submitted
            // request never asks the client for a code (they don't pick
            // the eventual API identifier), so one is auto-generated
            // from the title here, same as store()'s "left blank" path.
            // Without this, an approved-without-edit self-service
            // template would have no template_code at all and could
            // never be reached by /v1/messages/send-template.
            'template_code' => MessageTemplate::generateTemplateCode($data['title']),
        ]);

        $this->templateService->notifyPendingReview($template->fresh());

        return response()->json(['message' => 'Template request submitted.', 'data' => $template], 201);
    }

    /**
     * GET /api/alerts/message-templates/mine -- every template belonging
     * to the caller's own account, ANY status (unlike available() above,
     * which is approved-only and shaped for the Send Alert form). Gives
     * a plain Client Admin/User -- who can never reach the permission:
     * manage-templates index() below -- visibility into what they've
     * requested and its current review status, closing the "I submitted
     * a request, now where do I see it?" gap submitRequest() alone left
     * open. Same send-messages tier as every other route in this group.
     */
    public function myTemplates(Request $request): JsonResponse
    {
        $user = $request->user();

        // [Feature, disclosed, Super-Admin only]: Super Admin has no
        // single "my account" to resolve here (requireAccount() can only
        // fall back to an arbitrary first account under APP_ENV=local,
        // and 422s outside local) -- "My Templates" means something
        // different for Super Admin, who is the one caller that can see
        // every account's templates elsewhere (index(), available()).
        // Mirrors available()'s own Super-Admin branch: every template,
        // any status (this list's whole point is seeing pending/rejected
        // too, unlike available()'s approved-only), Global/own first,
        // each tagged with its owning account's name.
        if ($user->isSuperAdmin()) {
            $templates = MessageTemplate::query()
                ->with('account:id,company_name')
                ->orderByRaw('account_id IS NOT NULL')
                ->orderByDesc('id')
                ->get(['id', 'account_id', 'title', 'industry_type', 'status', 'rejection_reason', 'created_at', 'template_code'])
                ->each(function (MessageTemplate $t) {
                    $t->setAttribute('is_global', $t->account_id === null);
                    $t->setAttribute('account_name', $t->account?->company_name ?? 'Global (every client)');
                    $t->makeHidden('account_id');
                });

            return response()->json(['data' => $templates]);
        }

        $account = $this->requireAccount($request, 'Select a client/tenant account to view its templates (pass ?account_id=).');

        // Own templates (any status) PLUS the platform's approved Global Templates -- the same visibility
        // rule as available()/approvedFor(): global means account_id null, and only an approved one is
        // shared. A global row is never copied into the tenant; it is read straight from its one record.
        $templates = MessageTemplate::query()
            ->where(fn ($q) => $q->where('account_id', $account->id)
                ->orWhere(fn ($qg) => $qg->whereNull('account_id')->where('status', 'approved')))
            ->orderByDesc('id')
            // + the message and its Meta details, for the Meta Templates page (2026-10-18).
            ->get(['id', 'account_id', 'title', 'industry_type', 'status', 'rejection_reason', 'created_at', 'template_code',
                'template_body', 'category', 'language', 'header_type', 'meta_template_name', 'meta_template_status'])
            ->each(function (MessageTemplate $t) {
                $t->setAttribute('is_global', $t->account_id === null);
                $t->makeHidden('account_id');
            });

        return response()->json(['data' => $templates]);
    }

    /**
     * POST /api/admin/templates/{id}/test -- Strict 1-Template-Per-Client &
     * Testing Gate. Fires ONE real WhatsApp send through this template
     * regardless of its approval status (a pending template must be
     * test-fireable -- that is the entire point of a pre-approval gate),
     * and only on a confirmed successful send does it flip
     * is_super_admin_tested = true / tested_at = now(). approve() refuses
     * to run at all until that flag is set.
     *
     * Deliberately does NOT go through TemplateMessageDispatcher::dispatch()
     * -- dispatch() requires MessageTemplate::approvedFor($accountId),
     * which a template being tested (by definition, not yet approved) can
     * never satisfy. This is a parallel, narrower send path:
     *   - skips the approval-status gate entirely,
     *   - skips per-message quota deduction -- a Super Admin's test-fire
     *     is not billable client usage and must never consume a tenant's
     *     paid message quota,
     *   - prefixes the outgoing text with "[TEST] " so the recipient (and
     *     any WhatsApp chat history) can never mistake it for a real
     *     alert,
     *   - ALWAYS sends through Account::platformDevice() -- the Super
     *     Admin's OWN scanned WhatsApp connection.
     *
     * Tiered Template Approval Workflow for 3-Tier Hierarchy --
     * explicitly Super-Admin-only, EVEN THOUGH this route shares the
     * same permission:manage-templates gate an Agent now also holds. An
     * Agent test-firing here would spend a send through the SUPER
     * ADMIN'S OWN connected WhatsApp number, not their own -- a real
     * cross-tenant abuse surface, not a hierarchy permission this
     * feature was asked to grant. Agents review/approve/reject/edit
     * content without a live test-fire in this pass; the mandatory
     * real-world test remains a Super-Admin-only step immediately before
     * 'approved', unchanged.
     */
    public function test(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only Super Admin may test-fire a template through the platform device.');

        $template = MessageTemplate::findOrFail($id);
        $account = Account::platformDevice();

        $data = $request->validate([
            'recipient_phone' => ['required', 'string', 'max:20'],
            'variables' => ['sometimes', 'array'],
            ...MessageTemplate::variableValidationRules($template->effectiveVariablesSchema()),
        ]);

        if (PaymentAlertDispatcher::isWhatsAppDisconnected($account)) {
            return response()->json([
                'message' => 'Your WhatsApp test device is disconnected. Please scan WhatsApp and send again.',
                'error_code' => 'WHATSAPP_DISCONNECTED',
            ], 422);
        }

        $renderVariables = $data['variables'] ?? [];
        foreach ($template->effectiveVariablesSchema() as $field) {
            if (! array_key_exists($field['key'], $renderVariables)) {
                $renderVariables[$field['key']] = '';
            }
        }

        $renderedMessage = '[TEST] '.TemplateRenderer::render($template->template_body, $renderVariables);

        $normalizedPhone = PhoneNumberNormalizer::normalize($data['recipient_phone']);
        if ($normalizedPhone === '') {
            return response()->json(['message' => "Recipient phone number '{$data['recipient_phone']}' is not a valid number after normalization."], 422);
        }

        try {
            $driver = WhatsAppEngineFactory::make($account);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Media Templates (QR/Baileys-only) -- the Testing Gate's whole
        // point is proving a template actually sends correctly before it
        // can be approved (is_super_admin_tested below); test-firing a
        // media template as plain text would rubber-stamp it without
        // ever exercising the media path. Reuses TemplateMessageDispatcher::
        // resolveMediaMetaData() (no send-time override here -- a test-fire
        // only ever exercises the template's own configured
        // header_media_url) so "is there usable media" is answered
        // identically to a real send.
        $metaData = [
            'template_id' => $template->id,
            'test' => true,
            ...TemplateMessageDispatcher::resolveMediaMetaData($template, $account, mediaUrl: null),
        ];

        $result = $driver->sendMessage($normalizedPhone, $renderedMessage, $metaData);

        if (empty($result['success'])) {
            return response()->json(['message' => $result['error'] ?? 'The WhatsApp engine rejected the test message.'], 422);
        }

        $template->forceFill(['is_super_admin_tested' => true, 'tested_at' => now()])->save();

        return response()->json([
            'message' => 'Test message sent.',
            'rendered_message' => $renderedMessage,
            'data' => $template->fresh(),
        ]);
    }

    /**
     * POST /api/message-templates -- Super Admin (any account, including
     * global/null) or, as of the Tiered Template Approval Workflow
     * feature, an Agent authoring directly for their own account or one
     * of their own Sub-Clients (Rule 4). Status is decided by
     * TemplateService::resolveCreationStatus() -- always 'pending' for
     * both of those callers (see that method's docblock); it is never
     * called with a plain-Client creator from this action, since a plain
     * Client can't reach this route (manage-templates isn't seeded onto
     * 'admin'/'user' -- see submitRequest() for that caller's own entry
     * point).
     */
    public function store(Request $request): JsonResponse
    {
        $this->normalizeTemplateCode($request);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'industry_type' => ['nullable', 'string', 'max:100'],
            'template_body' => ['required', 'string', 'max:4000'],
            'account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            // Media Templates (QR/Baileys-only) -- see MessageTemplate::
            // requiresHeaderMedia()/TemplateMessageDispatcher for how
            // these are used at send time. header_media_url is only
            // actually required when header_type is image/document;
            // omitting both keeps the pre-existing plain-text behavior
            // (header_type defaults to 'text' at the DB level).
            'header_type' => ['sometimes', 'string', Rule::in(MessageTemplate::HEADER_TYPES)],
            'header_media_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'url'],
            // Developer API: unique `template_code` -- optional here;
            // the Template creation form auto-suggests a slugified code
            // from the title, but a caller may leave it blank and let
            // generateTemplateCode() below derive one. normalizeTemplateCode()
            // above has already upper-cased/trimmed whatever was sent so
            // this format rule and the uniqueness check both see the
            // same value the row will actually be saved with.
            'template_code' => ['nullable', 'string', 'max:100', 'regex:/^[A-Z0-9_]+$/', Rule::unique('message_templates', 'template_code')],
            // Phase 4 Task 5 -- the Meta-specific half of a template. All
            // optional: a QR template omits every one of them and behaves
            // exactly as before. assertMetaTemplateFields() below enforces
            // that they may only be set for an account actually on the
            // Meta provider.
            'language' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
            'category' => ['sometimes', 'nullable', 'string', Rule::in(MessageTemplate::META_CATEGORIES)],
            'meta_template_name' => ['sometimes', 'nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'meta_template_status' => ['sometimes', 'nullable', 'string', Rule::in(MessageTemplate::META_STATUSES)],
            ...$this->variablesSchemaRules(),
        ]);

        $user = $request->user();
        $agentAccount = $this->agentAccountOrNull($user);
        $targetAccount = ! empty($data['account_id']) ? Account::findOrFail($data['account_id']) : null;

        if ($agentAccount) {
            // Tiered Template Approval Workflow, Rule 4 -- an Agent may
            // only author directly for its own account or one of its own
            // Sub-Clients, and (unlike Super Admin) can never create a
            // global template -- account_id is required for this caller.
            abort_if($targetAccount === null, 422, 'Select an account to create this template for -- global templates remain Super-Admin-only.');
            abort_unless(
                $targetAccount->id === $agentAccount->id || $targetAccount->agent_id === $agentAccount->id,
                404
            );
        }

        // Phase 4 Task 5 -- Meta fields are only valid for a Meta-provider
        // account, and every body {{token}} must be declared. Both run
        // AFTER the ownership guards above so a caller can never use the
        // error text to probe another tenant's account.
        $this->assertMetaTemplateFields($data, $targetAccount);
        $this->assertVariableStructure($data);
        $this->assertComponentStructure($data);

        // [Removed, disclosed]: creation here used to be blocked when the
        // target client already had an approved template live
        // (assertSingleApprovedTemplatePerAccount()). Multiple templates
        // per client are now allowed — see submitRequest()'s own note.
        // [Behavior change, disclosed, explicitly requested]: a global
        // template (account_id null) is reachable only by Super Admin
        // (the Agent guard above requires targetAccount), so this matches
        // resolveCreationStatus()'s own Super-Admin branch — 'approved'
        // immediately, not 'pending'.
        // QA fixes (2026-10-14): the client's plan template limit applies to a
        // template an agent creates for it too (Super Admin is exempt inside).
        if ($targetAccount && $targetAccount->account_type === 'client') {
            app(\App\Services\Billing\PlanLimits::class)->assertCanAddTemplate($targetAccount, $user);
        }

        $status = $targetAccount
            ? $this->templateService->resolveCreationStatus($user, $targetAccount)
            : 'approved'; // global -- Super Admin only, per the Agent guard above.

        if (empty($data['template_code'])) {
            $data['template_code'] = MessageTemplate::generateTemplateCode($data['title']);
        }

        $template = MessageTemplate::create([
            ...$data,
            'status' => $status,
            'created_by' => $user->id,
        ]);

        return response()->json(['message' => 'Template created.', 'data' => $template], 201);
    }

    /**
     * PUT /api/message-templates/{id} -- also how a template is
     * "assigned" to (or unassigned/globalized from) a specific client:
     * account_id is just another editable field, not a separate
     * sub-resource -- the same shape store() already accepts.
     *
     * Tiered Template Approval Workflow, Rule 1 ("the assigned Agent
     * can ... edit the template") -- an Agent may edit any template
     * already scoped to their own account or one of their own
     * Sub-Clients, at any status (this predates and is independent of
     * approve()/reject()'s own 'pending_agent_review'-only gate below --
     * editing content is not itself a review decision). Re-assigning
     * account_id away from their own tree is blocked the same way
     * store() blocks creating outside it.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $template = MessageTemplate::findOrFail($id);
        $user = $request->user();
        $agentAccount = $this->agentAccountOrNull($user);

        if ($agentAccount) {
            $this->assertAgentOwnsTemplate($agentAccount, $template);
        }

        $this->normalizeTemplateCode($request);

        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'industry_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'template_body' => ['sometimes', 'string', 'max:4000'],
            'account_id' => ['sometimes', 'nullable', 'integer', 'exists:accounts,id'],
            // Media Templates (QR/Baileys-only) -- same rule shape as
            // store() above.
            'header_type' => ['sometimes', 'string', Rule::in(MessageTemplate::HEADER_TYPES)],
            'header_media_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'url'],
            // Developer API: unique `template_code` -- same format rule
            // as store(), ignoring this template's own row so re-saving
            // its existing code doesn't 422 against itself.
            'template_code' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[A-Z0-9_]+$/', Rule::unique('message_templates', 'template_code')->ignore($template->id)],
            // Phase 4 Task 5 -- the Meta-specific half of a template. All
            // optional: a QR template omits every one of them and behaves
            // exactly as before. assertMetaTemplateFields() below enforces
            // that they may only be set for an account actually on the
            // Meta provider.
            'language' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
            'category' => ['sometimes', 'nullable', 'string', Rule::in(MessageTemplate::META_CATEGORIES)],
            'meta_template_name' => ['sometimes', 'nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'meta_template_status' => ['sometimes', 'nullable', 'string', Rule::in(MessageTemplate::META_STATUSES)],
            ...$this->variablesSchemaRules(prefix: 'sometimes'),
        ]);

        // Phase 4 Task 5 -- same two guards as store(). The account used
        // for the provider check is the one the template will belong to
        // AFTER this update (account_id is itself editable here).
        $resolvedAccountId = array_key_exists('account_id', $data) ? $data['account_id'] : $template->account_id;
        $this->assertMetaTemplateFields($data, $resolvedAccountId ? Account::find($resolvedAccountId) : null);
        $this->assertVariableStructure($data, $template);
        $this->assertComponentStructure($data);

        // Clearing the code (explicitly sent blank) re-derives one from
        // the template's title rather than leaving it null -- an
        // approved template with no template_code could never be
        // reached by the Developer API again.
        if (array_key_exists('template_code', $data) && empty($data['template_code'])) {
            $data['template_code'] = MessageTemplate::generateTemplateCode($data['title'] ?? $template->title, ignoreId: $template->id);
        }

        // Switching a template back to 'text' drops any previously-set
        // media URL rather than leaving it stale -- MessageTemplate::
        // requiresHeaderMedia() already guards on header_type too, so a
        // leftover URL is harmless either way, but this keeps the two
        // fields from silently disagreeing once an admin can see both in
        // the edit form.
        if (($data['header_type'] ?? null) === 'text') {
            $data['header_media_url'] = null;
        }

        if (array_key_exists('account_id', $data) && $data['account_id'] !== $template->account_id) {
            if ($agentAccount) {
                $newTarget = $data['account_id'] ? Account::findOrFail($data['account_id']) : null;
                abort_if(
                    $newTarget === null || ! ($newTarget->id === $agentAccount->id || $newTarget->agent_id === $agentAccount->id),
                    404
                );
            }

            // [Removed, disclosed]: (re)assigning a template to a client
            // used to be blocked the same way store() was when that
            // client already had an approved template live. No longer
            // enforced — see submitRequest()'s own note.
        }

        $template->fill($data)->save();

        return response()->json(['message' => 'Template updated.', 'data' => $template->fresh()]);
    }

    /**
     * PATCH /api/message-templates/{id}/approve
     *
     * Super Admin: unchanged -- retains override permission to approve
     * ANY template directly regardless of its current status (Tiered
     * Template Approval Workflow, Rule 3). A prior successful test-fire
     * (is_super_admin_tested) is NOT required (owner request 2026-10-05).
     *
     * Agent: a NEW branch (Rule 1) -- may only "approve" a
     * 'pending_agent_review' template belonging to one of their own
     * Sub-Clients, and doing so never sets 'approved' directly (see
     * TemplateService's docblock for why) -- it forwards to
     * routeAfterAgentApproval()'s result ('pending' or
     * 'pending_meta_approval', by that Sub-Client's engine type) and
     * notifies Super Admin that it's now awaiting their final review.
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $template = MessageTemplate::findOrFail($id);
        $user = $request->user();
        $agentAccount = $this->agentAccountOrNull($user);

        if (! $agentAccount) {
            // [Changed, owner request 2026-10-05]: the Testing Gate no longer blocks approval. A Super Admin may approve
            // before (or without) a test-fire; POST /admin/templates/{id}/test stays available and still records
            // is_super_admin_tested / tested_at, but that flag is now informational only.
            // [Removed, disclosed]: approving used to be blocked when the
            // account already had a DIFFERENT approved template live.
            // Multiple approved templates per client are now allowed —
            // see submitRequest()'s own note; the Testing Gate above
            // (is_super_admin_tested) is unaffected and still enforced.
            // QA fixes (2026-10-14): a Meta (Cloud API) client's template must be a real
            // Meta template — it is submitted to the client's WhatsApp Business Account
            // and becomes sendable when Meta approves it (webhook / templates:sync-meta).
            $account = $template->account;
            if ($account && $account->currentSubscription?->engine_type === 'meta' && $template->meta_template_status !== 'APPROVED') {
                try {
                    $submitted = app(\App\Services\Templates\MetaTemplateSubmitter::class)->submit($template, $account);
                } catch (\RuntimeException $e) {
                    return response()->json(['message' => $e->getMessage(), 'error_code' => 'META_TEMPLATE_SUBMIT_FAILED'], 422);
                }
                $template->forceFill([
                    'meta_template_name' => $submitted['name'],
                    'language' => $template->language ?: 'en_US',
                    'category' => $template->category ?: 'UTILITY',
                    'meta_template_status' => $submitted['status'],
                    'status' => $submitted['status'] === 'APPROVED' ? 'approved' : 'pending_meta_approval',
                ])->save();
                if ($submitted['status'] === 'APPROVED') {
                    $this->templateService->notifyApproved($template->fresh());
                }

                return response()->json([
                    'message' => $submitted['status'] === 'APPROVED' ? 'Template approved by Meta.' : 'Template sent to Meta for approval. It can be used once Meta approves it.',
                    'data' => $template->fresh(),
                ]);
            }

            $template->forceFill(['status' => 'approved'])->save();
            $this->templateService->notifyApproved($template->fresh());

            return response()->json(['message' => 'Template approved.', 'data' => $template->fresh()]);
        }

        $this->assertAgentOwnsTemplate($agentAccount, $template);
        abort_unless($template->status === 'pending_agent_review', 422, 'This template is not awaiting your review.');

        $nextStatus = $this->templateService->routeAfterAgentApproval($template->account);
        $template->forceFill(['status' => $nextStatus])->save();
        $this->templateService->notifyPendingReview($template->fresh());

        return response()->json(['message' => 'Template approved and forwarded for final review.', 'data' => $template->fresh()]);
    }

    /**
     * PATCH /api/message-templates/{id}/reject -- Super Admin: any
     * status, unchanged reach (Rule 3). Agent: only their own
     * 'pending_agent_review' Sub-Client submissions (Rule 1). Both
     * branches now accept an optional rejection_reason -- the column has
     * existed, unused, since the header_type/rejection_reason migration;
     * this feature is what finally wires it, and notifies the
     * submitting account's owner either way.
     */
    public function reject(Request $request, int $id): JsonResponse
    {
        $template = MessageTemplate::findOrFail($id);
        $user = $request->user();
        $agentAccount = $this->agentAccountOrNull($user);

        if ($agentAccount) {
            $this->assertAgentOwnsTemplate($agentAccount, $template);
            abort_unless($template->status === 'pending_agent_review', 422, 'This template is not awaiting your review.');
        }

        $data = $request->validate([
            'rejection_reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $template->forceFill([
            'status' => 'rejected',
            'rejection_reason' => array_key_exists('rejection_reason', $data) ? $data['rejection_reason'] : $template->rejection_reason,
        ])->save();

        $this->templateService->notifyRejected($template->fresh());

        return response()->json(['message' => 'Template rejected.', 'data' => $template->fresh()]);
    }

    /**
     * DELETE /api/message-templates/{id} -- deliberately Super-Admin-only,
     * unlike index/store/update/approve/reject above. Nothing in the
     * Tiered Template Approval Workflow spec grants an Agent delete
     * rights (Rule 1 lists only "approve, reject, or edit"); disclosed
     * here rather than silently extended.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        $template = MessageTemplate::findOrFail($id);
        $template->delete();

        return response()->json(['message' => 'Template deleted.']);
    }

    /**
     * Tiered Template Approval Workflow -- the caller's own Account when
     * (and only when) they are an Agent (Reseller), else null (Super
     * Admin, or -- unreachable via routing today, see each call site --
     * anyone else). Mirrors AccountController::callerAgentScopeId()
     * exactly, kept as a small local helper rather than a shared trait
     * since it returns the Account itself (needed here for
     * ->id/->agent_id checks and relation loads), not just an id.
     */
    private function agentAccountOrNull(User $user): ?Account
    {
        if ($user->isSuperAdmin()) {
            return null;
        }

        $account = $user->account;
        // QA fixes (2026-10-14): see AccountController::callerAgentScopeId().
        abort_unless($account?->account_type === 'agent', 403, 'Only the Super Admin or an agent can do this.');

        return $account;
    }

    /**
     * Guards every Agent-reachable {id} action so a caller gets the SAME
     * 404 for "doesn't exist" and "exists but isn't yours" -- same
     * non-disclosure precedent AccountController::assertCallerCanAccessAccount()
     * already applies. A global (account_id null) template is never
     * owned by any Agent.
     */
    private function assertAgentOwnsTemplate(Account $agentAccount, MessageTemplate $template): void
    {
        abort_if($template->account_id === null, 404);
        abort_unless(
            $template->account_id === $agentAccount->id || $template->account?->agent_id === $agentAccount->id,
            404
        );
    }

    /**
     * Developer API: unique `template_code` -- upper-cases and trims
     * whatever the caller sent (if anything) BEFORE validate() runs, so
     * the format regex and the uniqueness check both see the exact
     * value the row will be saved with, and a client that types
     * "payment_receipt_v1" gets the same, predictable
     * PAYMENT_RECEIPT_V1 a Super Admin typing it in upper-case would.
     * Leaves the field alone (including leaving it absent) when it
     * isn't present at all, so 'sometimes'/'nullable' in the rules
     * below still behave exactly as an ordinary omitted field would.
     */
    private function normalizeTemplateCode(Request $request): void
    {
        if (! $request->has('template_code')) {
            return;
        }

        $code = $request->input('template_code');

        $request->merge([
            'template_code' => is_string($code) ? strtoupper(trim($code)) : $code,
        ]);
    }

    /**
     * Variable Configurator Panel -- shared validation rules for the
     * variables_schema array a Super Admin/Agent submits from
     * store()/update(), or a Client submits from submitRequest().
     * `key` isn't cross-checked against template_body's {{tokens}} here
     * (a template_body edit and a variables_schema edit can arrive in
     * the same request in either order) -- MessageTemplate::effectiveVariablesSchema()
     * is what actually matters at send-time, and it already tolerates a
     * schema entry whose key has no matching {{token}} (simply unused)
     * or a {{token}} with no schema entry (falls back to the auto-derived
     * string/required default for that one key -- see that method).
     *
     * `$prefix` is 'required' on create, 'sometimes' on update, matching
     * every other field in store()/update()/submitRequest() above.
     *
     * @return array<string, array<int, mixed>>
     */
    private function variablesSchemaRules(string $prefix = 'nullable'): array
    {
        return [
            'variables_schema' => [$prefix, 'array'],
            'variables_schema.*.key' => ['required_with:variables_schema', 'string', 'max:100'],
            'variables_schema.*.label' => ['required_with:variables_schema', 'string', 'max:255'],
            'variables_schema.*.type' => ['required_with:variables_schema', 'string', Rule::in(MessageTemplate::VARIABLE_TYPES)],
            'variables_schema.*.required' => ['required_with:variables_schema', 'boolean'],
            'variables_schema.*.options' => ['required_if:variables_schema.*.type,select', 'array'],
            'variables_schema.*.options.*' => ['string', 'max:255'],
            // Phase 4 Task 7 -- optional Meta component placement. Omitted
            // entirely by every pre-existing schema, which then means
            // 'body', exactly as before.
            'variables_schema.*.component' => ['sometimes', 'nullable', 'string', Rule::in(MessageTemplate::VARIABLE_COMPONENTS)],
            'variables_schema.*.button_sub_type' => ['sometimes', 'nullable', 'string', Rule::in(MessageTemplate::BUTTON_SUB_TYPES)],
            'variables_schema.*.button_index' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:9'],
        ];
    }

    // [Removed, disclosed]: assertSingleApprovedTemplatePerAccount() used
    // to live here, blocking a client from ever having more than one
    // APPROVED template at a time (called from store()/submitRequest()/
    // update()/approve()). Per explicit product decision, clients may now
    // hold multiple approved templates simultaneously -- e.g. one per use
    // case (payment confirmation, property inquiry, ...) -- selected by
    // template_id on Send Alert exactly as MessageTemplate::scopeApprovedFor()
    // and TemplateMessageDispatcher already supported natively (neither
    // ever assumed "the one" template for an account; this method was the
    // only place that limit was actually enforced). Removed rather than
    // left dead, so a future reader isn't left wondering why it's unused.

    /**
     * Phase 4 Task 5 -- requirement 4: a Meta template may only belong to
     * an account actually using the Meta provider. A QR account has no
     * WABA, so a meta_template_name on one of its templates could never
     * resolve to anything at send time; accepting it would store a
     * permanently unusable record and mislead the operator into thinking
     * the template was live.
     *
     * $account is null only for a Super-Admin GLOBAL template (account_id
     * null), which has no single engine to check -- those are allowed to
     * carry Meta fields, exactly as they are allowed to be sent by any
     * tenant today.
     *
     * @param array<string, mixed> $data
     */
    private function assertMetaTemplateFields(array $data, ?Account $account): void
    {
        $metaFields = array_filter([
            'language' => $data['language'] ?? null,
            'category' => $data['category'] ?? null,
            'meta_template_name' => $data['meta_template_name'] ?? null,
            'meta_template_status' => $data['meta_template_status'] ?? null,
        ], static fn ($value) => filled($value));

        if ($metaFields === [] || $account === null) {
            return;
        }

        if ($account->currentSubscription?->engine_type !== 'meta') {
            abort(422, 'Meta template fields (language, category, Meta template name/status) can only be set for an account using the Meta Cloud API provider.');
        }

        // Meta rejects a template send whose language does not match the
        // registered template exactly, so a Meta-registered name without a
        // language is an unusable record.
        if (filled($metaFields['meta_template_name'] ?? null) && ! filled($metaFields['language'] ?? null)) {
            abort(422, 'A Meta template name also requires a language code (for example "en_US").');
        }
    }

    /**
     * Phase 4 Task 5 -- requirement 6: every {{token}} in the body must be
     * declared by the configured variables_schema.
     *
     * Once variables_schema is non-empty it becomes authoritative
     * (MessageTemplate::effectiveVariablesSchema()), so an undeclared body
     * token is never collected, never required and never substituted --
     * TemplateRenderer leaves an unmatched token untouched and the
     * RECIPIENT receives the literal string "{{amount}}". Validated at
     * write time so a template can never reach the approved/sendable state
     * in that shape.
     *
     * @param array<string, mixed> $data
     */
    private function assertVariableStructure(array $data, ?MessageTemplate $existing = null): void
    {
        $body = $data['template_body'] ?? $existing?->template_body;
        $schema = array_key_exists('variables_schema', $data)
            ? $data['variables_schema']
            : $existing?->variables_schema;

        if (! is_string($body)) {
            return;
        }

        $undeclared = MessageTemplate::undeclaredVariableNamesFor($body, is_array($schema) ? $schema : null);

        if ($undeclared !== []) {
            abort(422, 'The template body uses variable(s) the configurator does not define: '
                .implode(', ', array_map(static fn (string $k) => '{{'.$k.'}}', $undeclared))
                .'. Add them in the Variable Configurator or remove them from the body.');
        }
    }

    /**
     * Phase 4 Task 8 -- WRITE-TIME structural validation of the Meta
     * component markers Task 7 introduced (`component`,
     * `button_sub_type`, `button_index`).
     *
     * variablesSchemaRules() above already constrains each key's VALUE
     * (Rule::in for component/button_sub_type, integer 0-9 for the index)
     * and so returns proper field-level 422 errors for an invalid
     * component or sub-type. What a per-key rule cannot express is the
     * relationship BETWEEN keys, which is what this method covers:
     *
     *   - a button parameter must declare both a sub-type and an index
     *     (Meta addresses a button positionally; there is nothing to
     *     infer either from);
     *   - a non-button parameter must not carry button metadata at all --
     *     it is meaningless on a body/header parameter and reads as a
     *     mis-set component that would silently send the wrong payload;
     *   - two parameters must not claim the same button index. Meta's
     *     url and quick_reply buttons each accept exactly ONE runtime
     *     parameter, so a second variable on the same index is always a
     *     configuration mistake.
     *
     * Deliberately WRITE-time only. TemplateComponentTranslator's
     * send-time componentStructureErrors() is unchanged: it stays the
     * last line of defence for rows written before this check existed
     * (or through some other path), and it is not made stricter here --
     * that would turn a template that sends today into one that fails,
     * which is not this task's remit.
     *
     * A schema with no `component` key anywhere -- i.e. every template
     * written before Task 7 -- passes untouched: absent means 'body',
     * and a body field carries no button metadata to object to.
     *
     * @param array<string, mixed> $data
     */
    private function assertComponentStructure(array $data): void
    {
        if (! array_key_exists('variables_schema', $data) || ! is_array($data['variables_schema'])) {
            return;
        }

        $usedButtonIndexes = [];

        foreach ($data['variables_schema'] as $field) {
            if (! is_array($field)) {
                continue;
            }

            $key = $field['key'] ?? '(unnamed)';
            $component = filled($field['component'] ?? null) ? $field['component'] : 'body';
            $subType = $field['button_sub_type'] ?? null;
            $index = $field['button_index'] ?? null;
            $hasSubType = filled($subType);
            $hasIndex = $index !== null && $index !== '';

            if ($component !== 'button') {
                if ($hasSubType || $hasIndex) {
                    abort(422, "\"{$key}\" is a {$component} parameter, so it cannot carry button settings. Set its component to Button, or clear its button type and index.");
                }

                continue;
            }

            if (! $hasSubType) {
                abort(422, "\"{$key}\" is a button parameter, so it needs a button type (URL or Quick Reply).");
            }

            if (! $hasIndex) {
                abort(422, "\"{$key}\" is a button parameter, so it needs a button index -- the button's own position in the registered Meta template.");
            }

            $index = (int) $index;

            if (in_array($index, $usedButtonIndexes, true)) {
                abort(422, "Button index {$index} is already used by another variable. Each Meta button takes exactly one parameter, so every button parameter needs its own index.");
            }

            $usedButtonIndexes[] = $index;
        }
    }
}
