<?php

namespace App\Services\Chatbot;

use App\Jobs\ProcessDeferredInboundMessageJob;
use App\Models\Account;
use App\Models\ChatbotLog;
use App\Models\ChatbotRule;
use App\Models\MessageDispatchLog;
use App\Services\WhatsApp\WhatsAppEngineFactory;
use App\Services\Messaging\InboundEventGate;
use App\Services\WhatsApp\JourneyExecutionRecorder;
use App\Services\WhatsApp\WhatsAppJourneyEngine;
use App\Services\Messaging\MessageQuotaService;
use App\Support\QueueDelay;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Module 10 — the pattern matcher and auto-reply dispatcher. Called from
 * both MetaWebhookController (real inbound Meta messages) and the new
 * internal Baileys inbound-message endpoint (Internal\WhatsAppInboundController)
 * with the SAME signature, so there is exactly one place matching/reply
 * logic lives regardless of which engine the message arrived on.
 *
 * `response_payload` shapes by `response_type` (all built by the tenant
 * via ChatbotRuleController, validated there):
 *   text:        {"text": "..."}
 *   media:       {"media_type": "image"|"document"|"video"|"audio", "url": "...", "caption"?: "...", "filename"?: "..."}
 *   interactive: {"body": "...", "interactive_type": "button"|"list",
 *                 // interactive_type = "button":
 *                 "buttons"?: [{"id": "...", "title": "..."}, ...]  (max 3, Meta's own limit),
 *                 // interactive_type = "list":
 *                 "button_text"?: "...", "sections"?: [{"title": "...", "rows": [{"id","title","description"?}]}]}
 *
 * Only Meta-shaped `driverMetaData` is built here (passed through
 * unmodified to WhatsAppDriverInterface::sendMessage's $metaData param) —
 * BaileysDriver forwards whatever it's given to a qr-engine-service
 * endpoint that does not exist yet (a gap disclosed since Module 5), so
 * media/interactive replies on the 'qr' engine will not actually render
 * anything richer than what that future endpoint chooses to support.
 */
class ChatbotEngineService
{
    /** Meta's own hard limit on quick-reply buttons per interactive message. */
    private const MAX_INTERACTIVE_BUTTONS = 3;

    /** Meta's own hard limit on a quick-reply button's title length. */
    private const MAX_BUTTON_TITLE_LENGTH = 20;

    /**
     * Module 5 (No-Code WhatsApp Journey Builder) addition: $referral is
     * an optional trailing param (backward-compatible with both existing
     * call sites — Internal\WhatsAppInboundController never passes it,
     * MetaWebhookController passes it only when the inbound message
     * carried a Click-to-WhatsApp referral). WhatsAppJourneyEngine is
     * tried FIRST, before any chatbot_rules matching — an active or
     * newly-triggered journey session owns the conversation; only when
     * it declines (no session, no flow trigger matched — the common
     * case for every tenant with zero WhatsAppFlow rows) does this fall
     * through to the pre-existing process() below, completely unchanged.
     * See WhatsAppJourneyEngine's class docblock for the full contract.
     */
    /**
     * Phase 7 Task 3 — $provider/$eventKey: the inbound message's durable
     * identity (Meta WAMID, QR/Baileys message id). Everything below runs
     * inside InboundEventGate: the conversation (account + phone) is
     * serialized, and an event key already claimed is skipped entirely —
     * no second Journey start or advance, no duplicate send, lead or
     * quota. Without a key (older callers) only the serialization applies.
     */
    public function handleInboundMessage(int $accountId, string $senderPhone, string $incomingMessage, ?array $referral = null, ?string $provider = null, ?string $eventKey = null): ?ChatbotLog
    {
        return $this->handleThroughGate($accountId, $senderPhone, $incomingMessage, $referral, $provider, $eventKey, 0, false);
    }

    /**
     * Phase 5 fix P5-9 — a message that found its conversation busy, retried
     * by ProcessDeferredInboundMessageJob. Identical processing (same gate,
     * same claim/de-duplication, same pipeline); only the busy outcome
     * differs: it is deferred again, up to the job's attempt limit.
     */
    public function handleDeferredInboundMessage(int $accountId, string $senderPhone, string $incomingMessage, ?array $referral, ?string $provider, ?string $eventKey, int $attempt, bool $runningSynchronously = false): ?ChatbotLog
    {
        return $this->handleThroughGate($accountId, $senderPhone, $incomingMessage, $referral, $provider, $eventKey, $attempt, $runningSynchronously);
    }

    private function handleThroughGate(int $accountId, string $senderPhone, string $incomingMessage, ?array $referral, ?string $provider, ?string $eventKey, int $attempt, bool $runningSynchronously): ?ChatbotLog
    {
        try {
            $gate = app(InboundEventGate::class)->run(
                $accountId,
                $senderPhone,
                $provider ?? 'unknown',
                $eventKey,
                function (?int $inboundEventId = null) use ($accountId, $senderPhone, $incomingMessage, $referral) {
                    // Phase 7 Task 7 — the inbound claim id correlates the journey's execution history.
                    // P5-7 — a `default` journey only takes a message no specific
                    // chatbot rule answers (evaluated lazily, only if one exists).
                    $ruleMatches = fn (): bool => $this->specificRuleMatches($accountId, $incomingMessage);

                    // 2026-10-19 — a journey's Human Handover gave this customer to a person: no
                    // automatic answers (journey or chatbot) until an agent resolves it in the Inbox.
                    if (app(\App\Services\WhatsApp\WhatsAppInbox::class)->isWithAgent($accountId, $senderPhone)) {
                        return null;
                    }

                    if (app(WhatsAppJourneyEngine::class)->handleInboundMessage($accountId, $senderPhone, $incomingMessage, $referral, $inboundEventId, $ruleMatches)) {
                        // Consumed by a Journey — no ChatbotLog row is created for
                        // it (flows do not yet have their own log table, a
                        // disclosed scope gap — see WhatsAppJourneyEngine::send()).
                        return null;
                    }

                    return $this->process($accountId, $senderPhone, $incomingMessage);
                },
            );

            // Phase 7 Task 7 — a skipped redelivery of a message a Journey handled.
            if (($gate['reason'] ?? null) === 'duplicate') {
                app(\App\Support\Observability\WebhookTally::class)->duplicates++;   // Phase 12 Task 3 — counted only
                app(JourneyExecutionRecorder::class)->recordDuplicate($accountId, $gate['original_event_id'] ?? null, $provider ?? 'unknown');
            }

            // Phase 5 fix P5-9 — another worker holds this conversation. The
            // gate returned at once (it no longer waits up to 10 s inside the
            // webhook request); the message is queued for a later attempt
            // instead of being dropped. Nothing was claimed or processed, so
            // the retry is a clean first attempt, still de-duplicated by the
            // event key.
            if (($gate['reason'] ?? null) === 'busy') {
                app(\App\Support\Observability\WebhookTally::class)->busy++;   // Phase 12 Task 3 — counted only
                $this->deferBusyMessage($accountId, $senderPhone, $incomingMessage, $referral, $provider, $eventKey, $attempt, $runningSynchronously);
            }

            return $gate['result'];
        } catch (Throwable $e) {
            // Both call sites (Meta webhook, Baileys internal endpoint) MUST
            // return a fast 2xx to their caller regardless of what happens
            // in here — an uncaught exception bubbling up would either make
            // Meta consider the webhook broken (and eventually disable it)
            // or fail an internal call qr-engine-service is waiting on.
            Log::error('ChatbotEngineService: unexpected failure processing an inbound message.', [
                'account_id' => $accountId,
                'exception' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Phase 5 fix P5-9 — queue a busy conversation's message for a later,
     * non-blocking attempt (ProcessDeferredInboundMessageJob). Given up (and
     * logged, as the old gate did after its 10 s wait) only once the attempt
     * limit — well past the conversation lease — is spent. Defensive: should
     * a deferred attempt ever run synchronously (a `sync`-driver connection),
     * it is not re-dispatched into a tight inline loop.
     */
    private function deferBusyMessage(int $accountId, string $senderPhone, string $incomingMessage, ?array $referral, ?string $provider, ?string $eventKey, int $attempt, bool $runningSynchronously): void
    {
        if ($runningSynchronously || $attempt >= ProcessDeferredInboundMessageJob::MAX_ATTEMPTS) {
            Log::error('ChatbotEngineService: conversation stayed busy; inbound message not processed.', [
                'account_id' => $accountId,
                'provider' => $provider ?? 'unknown',
                'attempts' => $attempt,
                'sync_queue' => $runningSynchronously,
            ]);

            return;
        }

        $next = $attempt + 1;

        // Explicitly the `database` connection + `journeys` queue — the same
        // durable queue Journey delays already use, drained by the scheduled
        // `queue:work database --queue=journeys` (routes/console.php) — so a
        // deferred message is kept and retried even where QUEUE_CONNECTION is
        // `sync` (which would run it inline at once, busy again).
        ProcessDeferredInboundMessageJob::dispatch($accountId, $senderPhone, $incomingMessage, $referral, $provider, $eventKey, $next)
            ->onConnection(ProcessDeferredInboundMessageJob::CONNECTION)
            ->onQueue(ProcessDeferredInboundMessageJob::QUEUE)
            ->delay(QueueDelay::after(ProcessDeferredInboundMessageJob::delayBeforeAttempt($next)));
    }

    private function process(int $accountId, string $senderPhone, string $incomingMessage): ?ChatbotLog
    {
        $account = Account::with('currentSubscription')->find($accountId);

        if (! $account) {
            Log::warning("ChatbotEngineService: account #{$accountId} not found — inbound message dropped.");

            return null;
        }

        // QA fixes (2026-10-14): auto-replies only while the plan includes the chatbot
        // (journeys already re-check their own capability at runtime).
        if (! $account->hasModuleEnabled('chatbot')) {
            return null;
        }

        $rule = $this->findMatchingRule($accountId, $incomingMessage);

        if (! $rule) {
            // No active rule matched AND no active fallback rule exists —
            // this is the ordinary, expected "chatbot has nothing to say"
            // case, not a failure.
            return $this->log($accountId, null, $senderPhone, $incomingMessage, null, 'ignored');
        }

        if (! $account->hasActiveSubscription()) {
            MessageDispatchLog::record($accountId, 'chatbot', $senderPhone, success: false, errorReason: 'No active subscription.', referenceType: 'chatbot_rule', referenceId: $rule->id);

            return $this->log($accountId, $rule->id, $senderPhone, $incomingMessage, null, 'failed');
        }

        $subscription = $account->currentSubscription;

        // Phase 5 Task 3 -- was a verbatim copy of
        // Subscription::computeStatus()'s exhaustion condition (the same
        // copy WhatsAppJourneyEngine and ProcessPaymentAlertJob carried).
        // hasQuotaFor(1) is exactly equivalent; see
        // MessageQuotaService's docblock. Advisory and unlocked, as
        // before -- the gate's timing is unchanged.
        if (! app(MessageQuotaService::class)->hasQuotaFor($subscription, 1)) {
            MessageDispatchLog::record($accountId, 'chatbot', $senderPhone, success: false, errorReason: 'No active subscription or quota exhausted.', referenceType: 'chatbot_rule', referenceId: $rule->id);

            return $this->log($accountId, $rule->id, $senderPhone, $incomingMessage, null, 'failed');
        }

        try {
            $driver = WhatsAppEngineFactory::make($account);
        } catch (RuntimeException $e) {
            MessageDispatchLog::record($accountId, 'chatbot', $senderPhone, success: false, errorReason: $e->getMessage(), referenceType: 'chatbot_rule', referenceId: $rule->id);

            return $this->log($accountId, $rule->id, $senderPhone, $incomingMessage, null, 'failed');
        }

        [$replyText, $driverMetaData] = $this->buildReply($rule);

        $result = $driver->sendMessage($senderPhone, $replyText, $driverMetaData);

        if (empty($result['success'])) {
            MessageDispatchLog::record($accountId, 'chatbot', $senderPhone, success: false, errorReason: $result['error'] ?? 'The WhatsApp engine rejected the message.', referenceType: 'chatbot_rule', referenceId: $rule->id, messagePreview: $replyText);

            return $this->log($accountId, $rule->id, $senderPhone, $incomingMessage, null, 'failed');
        }

        // Chatbot auto-replies consume the SAME message quota as payment
        // alerts — without this, the quota system Module 3-9 built would
        // be trivially bypassed by flooding a tenant's chatbot with
        // keyword triggers. Phase 5 Task 3: the lock-then-increment block
        // that used to sit here is now MessageQuotaService::consume(),
        // which also absorbs the null-safe handling this site already had
        // (a subscription deleted mid-request is a no-op, not a fatal).
        app(MessageQuotaService::class)->consume($subscription, 1);

        // [Bug fix, disclosed]: same has_media/media_url root cause as
        // TemplateMessageDispatcher/DirectMessageDispatcher -- see
        // MessageDispatchLog::record()'s own docblock. A 'media'-type
        // chatbot rule (buildMediaReply() above) actually attaches a
        // file; previously this was never reflected in the log. The
        // URL lives in the rule's own response_payload (see this
        // class's docblock for that shape), not in $driverMetaData --
        // buildMediaReply() re-shapes it into Meta's own {type,
        // <type>:{link,...}} contract before this point.
        MessageDispatchLog::record($accountId, 'chatbot', $senderPhone, success: true, referenceType: 'chatbot_rule', referenceId: $rule->id, messagePreview: $replyText, gatewayMessageId: $result['message_id'] ?? null, hasMedia: $rule->response_type === 'media', mediaUrl: $rule->response_type === 'media' ? ($rule->response_payload['url'] ?? null) : null);

        return $this->log($accountId, $rule->id, $senderPhone, $incomingMessage, $replyText, 'replied');
    }

    /**
     * Evaluates active rules in priority order (lower priority number
     * first) and returns the first non-fallback match. A 'fallback'-type
     * rule never wins this scan directly — every ordinary rule gets a
     * chance first, regardless of where the fallback row's own priority
     * number would otherwise place it in the list — and is returned only
     * if nothing else matched.
     */
    /**
     * P5-7 — does a chatbot rule OTHER than a fallback rule match this
     * message? The same evaluation process() runs (findMatchingRule()); a
     * default-trigger Journey steps aside for such a message.
     */
    private function specificRuleMatches(int $accountId, string $incomingMessage): bool
    {
        $rule = $this->findMatchingRule($accountId, $incomingMessage);

        return $rule !== null && $rule->match_type !== 'fallback';
    }

    private function findMatchingRule(int $accountId, string $incomingMessage): ?ChatbotRule
    {
        $rules = ChatbotRule::activeInEvaluationOrder($accountId)->get();
        $normalizedIncoming = mb_strtolower(trim($incomingMessage));

        $fallback = null;

        foreach ($rules as $rule) {
            if ($rule->match_type === 'fallback') {
                $fallback ??= $rule;

                continue;
            }

            if ($this->matches($rule, $incomingMessage, $normalizedIncoming)) {
                return $rule;
            }
        }

        return $fallback;
    }

    private function matches(ChatbotRule $rule, string $rawIncoming, string $normalizedIncoming): bool
    {
        $keywords = Collection::make($rule->keywords ?? [])
            ->map(fn ($kw) => (string) $kw)
            ->filter(fn ($kw) => $kw !== '');

        return match ($rule->match_type) {
            'exact' => $keywords->contains(fn (string $kw) => mb_strtolower(trim($kw)) === $normalizedIncoming),
            'contains' => $keywords->contains(fn (string $kw) => str_contains($normalizedIncoming, mb_strtolower($kw))),
            'starts_with' => $keywords->contains(fn (string $kw) => str_starts_with($normalizedIncoming, mb_strtolower($kw))),
            // Matched against the RAW (non-lowercased) message, deliberately —
            // an admin-authored PCRE pattern controls its own case
            // sensitivity via its own flags (e.g. "/hi/i"), so silently
            // lowercasing the subject first would surprise a pattern that
            // relies on case. @-suppressed: a malformed pattern (which
            // ChatbotRuleController::validateResponsePayload already tries
            // to reject at save time) must not throw a warning into a
            // webhook request; it's simply treated as "did not match".
            'regex' => $keywords->contains(fn (string $pattern) => @preg_match($pattern, $rawIncoming) === 1),
            default => false,
        };
    }

    /**
     * @return array{0: string, 1: array<string, mixed>} [replyText, driverMetaData]
     */
    private function buildReply(ChatbotRule $rule): array
    {
        $payload = $rule->response_payload ?? [];

        return match ($rule->response_type) {
            'text' => [(string) ($payload['text'] ?? ''), []],
            'media' => $this->buildMediaReply($payload),
            'interactive' => $this->buildInteractiveReply($payload),
            default => ['', []],
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildMediaReply(array $payload): array
    {
        $mediaType = in_array($payload['media_type'] ?? null, ['image', 'document', 'video', 'audio'], true)
            ? $payload['media_type']
            : 'document';

        $mediaObject = array_filter([
            'link' => $payload['url'] ?? null,
            'caption' => $payload['caption'] ?? null,
            // 'filename' is only meaningful for 'document' — Meta ignores
            // it for other types, so it's harmless to include regardless.
            'filename' => $payload['filename'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        return [(string) ($payload['caption'] ?? ''), ['type' => $mediaType, $mediaType => $mediaObject]];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildInteractiveReply(array $payload): array
    {
        $body = (string) ($payload['body'] ?? '');
        $isList = ($payload['interactive_type'] ?? 'button') === 'list';

        if ($isList) {
            $sections = Collection::make($payload['sections'] ?? [])
                ->map(fn ($section) => [
                    'title' => (string) ($section['title'] ?? ''),
                    'rows' => Collection::make($section['rows'] ?? [])
                        ->map(fn ($row) => array_filter([
                            'id' => (string) ($row['id'] ?? ''),
                            'title' => (string) ($row['title'] ?? ''),
                            'description' => $row['description'] ?? null,
                        ], fn ($v) => $v !== null && $v !== ''))
                        ->values()->all(),
                ])
                ->values()->all();

            $interactive = [
                'type' => 'list',
                'body' => ['text' => $body],
                'action' => [
                    'button' => (string) ($payload['button_text'] ?? 'Menu'),
                    'sections' => $sections,
                ],
            ];
        } else {
            $buttons = Collection::make($payload['buttons'] ?? [])
                ->take(self::MAX_INTERACTIVE_BUTTONS)
                ->map(fn ($btn) => [
                    'type' => 'reply',
                    'reply' => [
                        'id' => (string) ($btn['id'] ?? ''),
                        'title' => mb_substr((string) ($btn['title'] ?? ''), 0, self::MAX_BUTTON_TITLE_LENGTH),
                    ],
                ])
                ->values()->all();

            $interactive = [
                'type' => 'button',
                'body' => ['text' => $body],
                'action' => ['buttons' => $buttons],
            ];
        }

        return [$body, ['type' => 'interactive', 'interactive' => $interactive]];
    }

    private function log(
        int $accountId,
        ?int $ruleId,
        string $senderPhone,
        string $incomingMessage,
        ?string $replySent,
        string $status,
    ): ChatbotLog {
        return ChatbotLog::create([
            'account_id' => $accountId,
            'chatbot_rule_id' => $ruleId,
            'sender_phone' => $senderPhone,
            'incoming_message' => $incomingMessage,
            'reply_sent' => $replySent,
            'status' => $status,
        ]);
    }
}
