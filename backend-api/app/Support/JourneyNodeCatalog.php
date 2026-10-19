<?php

namespace App\Support;

/**
 * Phase 5 Task 7 — Journey Node Capability & Provider Entitlement
 * Foundation. The SERVER-SIDE statement of what each of the 27 palette
 * node types requires, in the two dimensions the Phase 1 architecture
 * already has:
 *
 *     PLAN -> ENTITLEMENT -> CAPABILITY -> PERMISSION -> USAGE/QUOTA
 *     Provider (qr | meta | none) — separate dimension
 *
 * WHY THIS FILE EXISTS AT ALL, given Task 6's "one canonical registry"
 * rule: the frontend registry cannot be the authorization source,
 * because the frontend is not a security boundary. Task 6 already
 * accepted one mirrored list (WhatsAppFlow::PALETTE_NODE_TYPES) under
 * the same reasoning. This adds the capability/provider columns to that
 * same mirror rather than starting a second one — and
 * JourneyNodeEntitlementTest reads the actual frontend registry file
 * and fails on ANY disagreement in either direction, so the mirror
 * cannot drift silently. The frontend remains the place a node is
 * DEFINED; this is the place it is ENFORCED.
 *
 * LEGACY TYPES ARE ABSENT ON PURPOSE. trigger/message/question/
 * condition/save_lead are the five types WhatsAppJourneyEngine has
 * shipped and executed since Module 5, on accounts that were never
 * required to hold an account_entitlements row for them. Adding a
 * capability requirement here would make an existing, working journey
 * un-saveable the moment its owner opened and re-saved it — a
 * regression, not an entitlement. They stay gated exactly as they are
 * today: module.guard:chatbot + the journey route permissions +
 * subscription.guard. See JourneyNodeAuthorizer.
 *
 * NO CREDENTIALS. This catalog contains capability slugs and provider
 * slugs only — no key, token, secret, gateway id or account identifier
 * of any kind, and nothing tenant-specific. It is a static product
 * fact, identical for every tenant.
 */
final class JourneyNodeCatalog
{
    /**
     * Provider slug for "this node needs no WhatsApp engine at all".
     * Matches the seeded `providers.slug` — the platform itself, not
     * "unknown" and not a placeholder.
     *
     * READ THIS BEFORE CHANGING A `providers` LIST. The slug means two
     * different things depending on which side of the check it sits on,
     * and conflating them is a real bug (it was one, mid-Task-7):
     *
     *   - In a node's `providers` list it is a REQUIREMENT of "none":
     *     the node is engine-independent, so it is available to every
     *     account, whatever engine that account runs — including an
     *     account with no engine at all.
     *   - As an ACCOUNT's resolved provider it means that account has no
     *     WhatsApp engine configured.
     *
     * So `providers: ['none']` does NOT mean "only accounts with no
     * engine". A node that genuinely needs WhatsApp lists 'qr' and/or
     * 'meta' and never 'none'.
     */
    public const PLATFORM_PROVIDER = 'none';

    /**
     * node type => ['capabilities' => string[], 'providers' => string[]].
     *
     * `capabilities` is an AND: every slug listed must be held.
     * `providers` is an OR: the account's engine must be one of them —
     * unless the list contains PLATFORM_PROVIDER, which waives the
     * engine requirement entirely (see that constant's docblock).
     * An empty `capabilities` means the node is pure control flow and
     * needs no entitlement of its own (it is still behind the Journey
     * route's module/permission/subscription guards).
     *
     * @var array<string, array{capabilities: array<int, string>, providers: array<int, string>}>
     */
    public const NODES = [
        // ---- Message (7) ----
        // An AI system prompt seeds the conversation; nothing is sent to
        // WhatsApp by the node itself, so it is a platform + 'ai' node.
        'prompt' => ['capabilities' => ['ai'], 'providers' => ['none']],
        // Plain and media sends: both engines genuinely do these today
        // (BaileysDriver and MetaCloudApiDriver are both wired for them).
        'text' => ['capabilities' => ['whatsapp_send'], 'providers' => ['qr', 'meta']],
        'image' => ['capabilities' => ['whatsapp_send'], 'providers' => ['qr', 'meta']],
        'video' => ['capabilities' => ['whatsapp_send'], 'providers' => ['qr', 'meta']],
        'document' => ['capabilities' => ['whatsapp_send'], 'providers' => ['qr', 'meta']],
        'audio' => ['capabilities' => ['whatsapp_send'], 'providers' => ['qr', 'meta']],
        'sticker' => ['capabilities' => ['whatsapp_send'], 'providers' => ['qr', 'meta']],

        // ---- Interactive (6) ----
        // WhatsApp interactive messages (list / quick-reply / CTA URL /
        // location & address requests) are Cloud API features. This
        // platform's Baileys driver implements none of them, so claiming
        // 'qr' here would be claiming provider support that does not
        // exist — exactly what §4 of this task forbids.
        'list' => ['capabilities' => ['whatsapp_send'], 'providers' => ['meta']],
        'external_url' => ['capabilities' => ['whatsapp_send'], 'providers' => ['meta']],
        'reply_button' => ['capabilities' => ['whatsapp_send'], 'providers' => ['meta']],
        // A static location message is an ordinary message type both
        // engines send — unlike the location REQUEST below, which is
        // interactive.
        'location' => ['capabilities' => ['whatsapp_send'], 'providers' => ['qr', 'meta']],
        'location_request' => ['capabilities' => ['whatsapp_send'], 'providers' => ['meta']],
        'address_request' => ['capabilities' => ['whatsapp_send'], 'providers' => ['meta']],

        // ---- Advanced (10) ----
        'flow' => ['capabilities' => ['whatsapp_send'], 'providers' => ['meta']],
        // An outbound HTTP call has no WhatsApp provider at all.
        'api' => ['capabilities' => ['external_api'], 'providers' => ['none']],
        // Payments run through PaymentGatewayFactory (Razorpay/Stripe),
        // which is provider-independent by construction — see
        // PaymentNodeConfig's docblock in the frontend registry.
        'payment' => ['capabilities' => ['payments'], 'providers' => ['none']],
        // Resolved against the existing Meta template system
        // (message_templates + TemplateMessageDispatcher's `!== 'meta'`
        // guard), so Meta-only is a statement of fact, not a tier rule.
        'template' => ['capabilities' => ['whatsapp_send'], 'providers' => ['meta']],
        // Pure control flow: branch identity only, nothing sent, nothing
        // called. No entitlement and no engine of its own.
        'conditional' => ['capabilities' => [], 'providers' => ['none']],
        // Commerce needs BOTH: the commerce entitlement AND the ability
        // to send a WhatsApp message to deliver it.
        'catalog' => ['capabilities' => ['whatsapp_send', 'commerce'], 'providers' => ['meta']],
        'product' => ['capabilities' => ['whatsapp_send', 'commerce'], 'providers' => ['meta']],
        // Agent and RAG reuse the existing 'ai' capability — see
        // Phase1FoundationSeeder::CAPABILITIES for why no separate slug
        // was invented.
        'agent' => ['capabilities' => ['ai'], 'providers' => ['none']],
        'rag' => ['capabilities' => ['ai'], 'providers' => ['none']],
        // Handing a conversation to a human is a CRM/inbox function.
        'human_intervention' => ['capabilities' => ['crm'], 'providers' => ['none']],
        // Phase 8 Task 16 — LLM-based intent routing (branches a classifier
        // chose, as distinct from 'conditional', which branches on a
        // rule evaluated against a variable). Reuses the existing 'ai'
        // capability, same reasoning as 'agent'/'rag' above. NOT in
        // RUNTIME_EXECUTABLE_TYPES below — see that constant's docblock:
        // it stays persistable as a DRAFT only, the same bucket every
        // other not-yet-wired palette node (api, payment, catalog, …)
        // is already in, so adding it here changes no existing journey's
        // behaviour and needs no engine change.
        'classifier' => ['capabilities' => ['ai'], 'providers' => ['none']],

        // ---- Utility (4) ----
        'code' => ['capabilities' => ['custom_code'], 'providers' => ['none']],
        'email' => ['capabilities' => ['email'], 'providers' => ['none']],
        // Chaining into another journey is the Journey product itself.
        'journey' => ['capabilities' => ['journey_automation'], 'providers' => ['none']],
        // Waiting is control flow, executed by the Phase 7 temporal
        // backbone (session parked 'waiting', journeys:resume-due).
        'delay' => ['capabilities' => [], 'providers' => ['none']],
    ];

    /**
     * P5-7 — RUNTIME TRUTH. The node types WhatsAppJourneyEngine::advance()
     * has a handler for today, and nothing else. This is the backend's
     * authoritative answer to "is this node executable?", distinct from
     * "does this node exist in the palette" (NODES above / the frontend
     * registry). Publishing or activating a journey that contains any
     * other type is refused (WhatsAppFlowController, 422
     * JOURNEY_NODE_NOT_EXECUTABLE), and a session that reaches one ends
     * with the deterministic `unsupported_node` outcome.
     *
     *   legacy:  trigger, message, question, condition, save_lead
     *   palette: delay (Phase 7 T1), conditional (T4), text + 4 media (T6),
     *            prompt + agent (Phase 8 T7 — through MeteredAiService),
     *            rag (Phase 8 T10 — KnowledgeRetriever + MeteredAiService)
     *
     * Since 2026-10-19 every palette type is listed here; a stored node of
     * any OTHER type (e.g. one retired later) stays persistable only as a
     * DRAFT, never publishable, and a session reaching it expires. The frontend registry's
     * `RUNTIME_EXECUTABLE_NODE_TYPES` export mirrors this list and
     * JourneyRuntimeSafetyTest fails on any disagreement.
     */
    public const RUNTIME_EXECUTABLE_TYPES = [
        'trigger', 'message', 'question', 'condition', 'save_lead',
        'delay', 'conditional', 'text', 'image', 'video', 'document', 'audio',
        'prompt', 'agent', 'rag',
        // Phase 3 — Meta Template: wired into WhatsAppJourneyEngine via
        // the existing TemplateMessageDispatcher (same shared send path
        // the Send Alert form and the public Template Message API use).
        'template',
        // Phase 4 — Meta Catalog/Product: wired into WhatsAppJourneyEngine
        // via the existing send() primitive (same pattern as the media
        // nodes), building a Cloud API 'interactive' payload
        // (product / product_list / catalog_message).
        'catalog', 'product',
        // Phase 5 — Meta Flow: wired into WhatsAppJourneyEngine via the
        // existing send() primitive, building a Cloud API
        // 'interactive' type 'flow' payload.
        'flow',
        // Task 24 — Connexxa parity: List and Reply Buttons each get a
        // genuine per-option outgoing handle (JourneyActionConfig::
        // LIST_ROW_HANDLES / REPLY_BUTTON_HANDLES), as distinct from the
        // legacy 'question' node's input_type:'list'/'buttons' (still one
        // NEXT edge for every answer, untouched). Wired into
        // WhatsAppJourneyEngine via the existing send() primitive to send,
        // and a dedicated resume path to route by the tapped option.
        'list', 'reply_button',
        // Task 26 — Connexxa parity, scoped: NOT real JavaScript (see
        // JourneyCodeSandbox's docblock for the explicit scope decision,
        // confirmed with the account owner). A tiny closed expression
        // language of this platform's own — arithmetic, string
        // concatenation, comparisons, booleans, if/else — against
        // var_local/var_system, writing one output variable. No loops,
        // no function calls, no eval of any kind.
        'code',
        // 2026-10-19 — the last 11 palette nodes (API first), each wired
        // into WhatsAppJourneyEngine: api (JourneyApiNodeRunner, through
        // OutboundUrlGuard), human_intervention (Inbox handover, bot
        // paused), external_url / location / sticker (one send),
        // location_request / address_request (send, then wait for the
        // shared location / address), email (JourneyEmailNodeRunner),
        // journey (sub-journey with return), payment (CRM invoice + pay
        // link, JourneyPaymentNodeRunner), classifier (AI branch pick).
        'api', 'human_intervention', 'external_url', 'location', 'location_request', 'address_request',
        'sticker', 'email', 'journey', 'payment', 'classifier',
    ];

    public static function isRuntimeExecutable(mixed $nodeType): bool
    {
        return is_string($nodeType) && in_array($nodeType, self::RUNTIME_EXECUTABLE_TYPES, true);
    }

    /**
     * Requirements for a node type, or null for a type this catalog does
     * not govern — an unknown type (rejected 422 by
     * WhatsAppFlowController::validateFlow()) or one of the five legacy
     * executable types (grandfathered; see this class's docblock).
     *
     * @return array{capabilities: array<int, string>, providers: array<int, string>}|null
     */
    public static function requirementsFor(string $nodeType): ?array
    {
        return self::NODES[$nodeType] ?? null;
    }

    /** @return array<int, string> */
    public static function types(): array
    {
        return array_keys(self::NODES);
    }
}
