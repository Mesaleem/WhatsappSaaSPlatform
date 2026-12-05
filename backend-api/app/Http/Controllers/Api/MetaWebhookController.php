<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InboundMessageEvent;
use App\Models\Lead;
use App\Models\MessageDispatchLog;
use App\Models\PaymentAlert;
use App\Models\SocialProviderConfig;
use App\Models\WhatsAppSession;
use App\Models\AdAttribution;
use App\Services\Ads\AdAttributionService;
use App\Services\Chatbot\ChatbotEngineService;
use App\Services\Crm\CaptureLeadLinker;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\Observability\WebhookTally;
use App\Support\PhoneNumberNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class MetaWebhookController extends Controller
{
    /**
     * How long a processed webhook event stays claimed against Meta's
     * at-least-once redelivery. Comfortably longer than Meta's documented
     * retry window, short enough that the cache store never accumulates
     * these indefinitely.
     */
    private const REDELIVERY_CLAIM_TTL_SECONDS = 86400;

    private static function deliveredClaimKey(string $wamid): string
    {
        return 'meta_wh_delivered:'.sha1($wamid);
    }

    /**
     * The ONLY way this controller establishes tenancy: the verified
     * metadata.phone_number_id on the webhook payload, matched against
     * whatsapp_sessions.meta_phone_number_id (unique as of Phase 4
     * Task 1). No account/tenant identifier is ever read from the
     * payload body itself.
     */
    private function resolveAccountId(?string $phoneNumberId): ?int
    {
        if (! $phoneNumberId) {
            return null;
        }

        $accountId = WhatsAppSession::query()
            ->where('meta_phone_number_id', $phoneNumberId)
            ->value('account_id');

        return $accountId !== null ? (int) $accountId : null;
    }

    /** Phase 10 Task 1 — the receiving tenant session (for attribution); same unique key as resolveAccountId(). */
    private function resolveSessionId(?string $phoneNumberId): ?int
    {
        if (! $phoneNumberId) {
            return null;
        }

        $id = WhatsAppSession::query()->where('meta_phone_number_id', $phoneNumberId)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * GET /api/webhooks/meta
     *
     * Meta's one-time subscription handshake. Called by Meta when the
     * webhook URL is registered in the App Dashboard (and whenever Meta
     * re-verifies it). PHP converts dotted query params to underscores,
     * so hub.mode/hub.verify_token/hub.challenge arrive as hub_mode/
     * hub_verify_token/hub_challenge.
     *
     * There is no account context on this request (Meta does not send one
     * at verification time), so the presented verify token is checked
     * against every configured tenant. Tokens are per-tenant random
     * strings (Str::random(40)), so a match is effectively unambiguous.
     */
    public function verify(Request $request): Response|JsonResponse
    {
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        if ($mode !== 'subscribe' || ! $token) {
            return response()->json(['message' => 'Invalid webhook verification request.'], 403);
        }

        // [Bug fix, Phase 4 Task 4]: this was ->exists() on the SQL
        // comparison alone. whatsapp_sessions is utf8mb4_unicode_ci, so
        // MySQL compares strings CASE-INSENSITIVELY -- a verify token
        // differing from the stored one only by letter case was accepted,
        // cutting the effective entropy of a Str::random(40) token from
        // 62 to 36 symbols per character. The indexed lookup is kept to
        // narrow candidates, then hash_equals() re-checks the match
        // exactly (and in constant time, so the endpoint cannot be used
        // as a byte-by-byte oracle either).
        $matches = WhatsAppSession::query()
            ->whereNotNull('meta_webhook_verify_token')
            ->where('meta_webhook_verify_token', $token)
            ->pluck('meta_webhook_verify_token')
            ->contains(fn ($stored) => is_string($stored) && hash_equals($stored, $token));

        // 2026-10-19 — the PLATFORM Meta app (Embedded Signup for every client) registers this
        // webhook once, before any client exists: its verify token is the one shown in Super
        // Admin → Social Gateway Settings → Meta → Webhook Verify Token.
        if (! $matches) {
            $platformToken = \App\Models\SocialProviderConfig::findByProviderCached('meta')?->webhook_verify_token;
            $matches = is_string($platformToken) && $platformToken !== '' && hash_equals($platformToken, (string) $token);
        }

        if (! $matches) {
            Log::warning('Meta webhook verification failed: no matching verify token.');

            return response()->json(['message' => 'Verification token mismatch.'], 403);
        }

        // Meta requires the raw challenge string echoed back, unmodified,
        // with a 200 status and no JSON wrapping.
        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    /**
     * POST /api/webhooks/meta
     *
     * Inbound event delivery: message status updates (sent/delivered/read/
     * failed) and, as of Module 10, actual inbound messages (value.
     * messages[]), routed into ChatbotEngineService.
     *
     * PARTIAL FIX (disclosed): 'failed' status callbacks are now also
     * correlated back to the message_dispatch_logs row that produced the
     * WAMID (via the new gateway_message_id column — see
     * correlateFailedStatus() below) and that row's status/error_reason
     * are updated, so a post-send rejection from Meta (e.g. a template
     * blocked, a recipient who opted out, an expired 24h session window)
     * now surfaces as 'failed' in Analytics/Message Logs instead of only
     * existing in this application's own text logs. 'sent'/'delivered'/
     * 'read' status callbacks are UNCHANGED — still Log::info only, not
     * persisted — because message_dispatch_logs.status only distinguishes
     * queued/sent/failed at send time; a delivered/read RECEIPT is a
     * different kind of fact (it would need its own timestamp column(s),
     * e.g. delivered_at/read_at, without corrupting that existing
     * send-time status) and that schema decision was judged too large to
     * make unprompted here. 'delivered' still separately correlates to
     * payment_alerts.gateway_message_id exactly as before, unaffected by
     * this change.
     *
     * HARDENED (Meta Webhook HMAC-SHA256 Hardening, refactored to be
     * DB-backed): every request is now passed through
     * assertValidSignature() below BEFORE any payload parsing/processing
     * — see that method's docblock for the exact verification and bypass
     * rules, and for the [Inference] this refactor relies on (that the
     * WhatsApp Cloud API webhook and the OAuth app credential share one
     * Meta App Secret). NOTE: this verification covers ONLY this endpoint
     * (/api/webhooks/meta, WhatsApp Cloud API). SocialWebhookController's
     * separate leadgen/comment webhook (/api/social/webhook/{provider})
     * now ALSO verifies X-Hub-Signature-256 for provider === 'meta', via
     * its own assertValidSignature($request, $provider) adapted from this
     * method — see that controller's handle() docblock. It reads the SAME
     * social_provider_configs.client_secret row this method does, so no
     * new schema was needed to close that gap.
     *
     * Module 9 addition: a 'delivered' status is correlated back to the
     * payment_alerts row that produced this WAMID (payment_alerts.
     * gateway_message_id, set by ProcessPaymentAlertJob on send) and, on a
     * match, fires a 'message.delivered' outbound webhook event. This only
     * works for accounts on the Meta engine — Baileys ('qr') has no
     * equivalent delivery-status callback wired into this backend (that
     * would require a new endpoint on qr-engine-service, which is outside
     * this module's Structural Context, the same disclosed boundary
     * Module 5 already drew for BaileysDriver::sendMessage()).
     *
     * Module 10 addition: value.messages[] entries of type 'text' are now
     * handed to ChatbotEngineService::handleInboundMessage(), resolving
     * the owning tenant via WhatsAppSession.meta_phone_number_id (the only
     * correlation key Meta's payload offers — it has no notion of our
     * account_id). Non-text inbound message types (image, audio, location,
     * button/interactive replies, etc.) are logged at debug level and NOT
     * matched against chatbot rules — the spec's matcher operates on
     * incoming TEXT, and Meta's own interactive-reply payloads use a
     * different shape (`interactive.button_reply.id` /
     * `interactive.list_reply.id`) that a future module can add explicit
     * handling for.
     */
    public function handle(Request $request): JsonResponse
    {
        // Phase 12 Task 3 — duration/outcome visibility ONLY. The delivery is processed by deliverEntries() exactly as
        // before (same order, same synchronous handling, same response); an exception or abort() still propagates
        // unchanged after the measurement line is written. Metrics go to the operational log, never activity_logs.
        $startedAt = hrtime(true);
        $tally = app(WebhookTally::class);
        $tally->statuses = $tally->messages = $tally->duplicates = $tally->busy = 0;   // one delivery per measurement
        $outcome = 'ok';
        $httpStatus = 200;

        try {
            return $this->deliverEntries($request);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            $outcome = 'rejected';
            $httpStatus = $e->getStatusCode();

            throw $e;
        } catch (\Throwable $e) {
            $outcome = 'failed';
            $httpStatus = 500;

            throw $e;
        } finally {
            $context = [
                'outcome' => $outcome,
                'http_status' => $httpStatus,
                'duration_ms' => round((hrtime(true) - $startedAt) / 1e6, 2),
                'statuses' => $tally->statuses,
                'messages' => $tally->messages,
                'duplicates_skipped' => $tally->duplicates,
                'busy_deferred' => $tally->busy,
            ];
            $outcome === 'ok' ? Log::info('Meta webhook handled.', $context) : Log::warning('Meta webhook not handled.', $context);
        }
    }

    private function deliverEntries(Request $request): JsonResponse
    {
        $scope = $this->assertValidSignature($request);
        $tally = app(WebhookTally::class);

        $entries = $request->input('entry', []);

        foreach ($entries as $entry) {
            $changes = $entry['changes'] ?? [];

            foreach ($changes as $change) {
                $value = $change['value'] ?? [];

                // Red-team 2026-12-05: a delivery signed with a TENANT's own app secret may only act on that
                // tenant's numbers / WhatsApp Business Accounts. Before, one tenant could sign a payload with its
                // own secret and add entries for another tenant's phone_number_id (fake CTWA referrals, leads,
                // chatbot replies billed to the victim). Platform-signed deliveries ($scope === null) are unchanged.
                if ($scope !== null && ! $this->inSignedScope($scope, $entry, $value)) {
                    Log::warning('Meta webhook entry dropped: outside the numbers of the app secret that signed it.', [
                        'phone_number_id' => $value['metadata']['phone_number_id'] ?? null,
                    ]);

                    continue;
                }

                if (($change['field'] ?? null) === 'message_template_status_update') {
                    $this->handleTemplateStatus($value, (string) ($entry['id'] ?? ''));

                    continue;
                }
                $statuses = $value['statuses'] ?? [];

                // [Hardening, Phase 4 Task 4]: the owning tenant is resolved
                // ONCE per change, from the webhook's own verified
                // metadata.phone_number_id -- never from anything in the
                // payload that names an account. Both correlations below
                // are then scoped to that account, so a status event can
                // only ever touch a row belonging to the number the event
                // is actually about (whatsapp_sessions.meta_phone_number_id
                // is unique as of Phase 4 Task 1, so this resolves to at
                // most one tenant).
                $statusAccountId = $this->resolveAccountId($value['metadata']['phone_number_id'] ?? null);

                foreach ($statuses as $status) {
                    $tally->statuses++;
                    Log::info('Meta WhatsApp status update received', [
                        'wamid' => $status['id'] ?? null,
                        'status' => $status['status'] ?? null,
                        // Phase 12 Task 3: the recipient's phone number is PII — logged masked (last 4 digits).
                        'recipient_id' => isset($status['recipient_id']) ? \App\Logging\Redactor::maskPhone((string) $status['recipient_id']) : null,
                        'timestamp' => $status['timestamp'] ?? null,
                        'phone_number_id' => $value['metadata']['phone_number_id'] ?? null,
                        'errors' => $status['errors'] ?? null,
                    ]);

                    // A status event whose phone_number_id resolves to no
                    // tenant is logged above and then dropped: with no
                    // verified owner there is no row it is entitled to
                    // modify.
                    if ($statusAccountId === null) {
                        continue;
                    }

                    if (($status['status'] ?? null) === 'delivered' && ! empty($status['id'])) {
                        $this->fireDeliveredWebhook($statusAccountId, $status['id']);
                    }

                    if (($status['status'] ?? null) === 'failed' && ! empty($status['id'])) {
                        $this->correlateFailedStatus($statusAccountId, $status['id'], $status['errors'] ?? null);
                    }
                }

                $messages = $value['messages'] ?? [];

                if (! empty($messages)) {
                    $tally->messages += count($messages);
                    $this->handleInboundMessages($value['metadata']['phone_number_id'] ?? null, $messages, $value['contacts'] ?? []);
                }
            }
        }

        // Meta requires a fast 200 response regardless of processing
        // outcome; failures here are logged, never surfaced as non-200s,
        // to avoid Meta disabling the webhook after repeated failures.
        return response()->json(['received' => true]);
    }

    /**
     * Meta Webhook HMAC-SHA256 Hardening — DB-backed refactor.
     *
     * Verifies the X-Hub-Signature-256 header Meta signs every webhook
     * delivery with, computed over the RAW (unparsed) request body. No
     * .env/config value is read for the secret any more — it is fetched
     * dynamically from social_provider_configs (provider='meta'),
     * .client_secret, via SocialProviderConfig::findByProviderCached()
     * (the same cached-lookup, cache-invalidated-on-save/delete helper
     * SocialAuthController's OAuth flow already relies on — Cache::
     * remember(3600s), so this adds no extra query per webhook delivery
     * once warm). hash_equals() is used for the comparison to avoid a
     * timing side channel on the byte-by-byte match.
     *
     * [Inference, load-bearing — flagged]: this reuses the SAME
     * client_secret column SocialAuthController uses as the Meta App's
     * OAuth client_secret, rather than a distinct field. Meta's platform
     * model has exactly one "App Secret" per Meta App (App Dashboard >
     * Settings > Basic), and that one value is documented to serve BOTH
     * as the OAuth client secret AND as the HMAC key for X-Hub-
     * Signature-256 on every webhook subscription registered under that
     * App — so this is correct as long as this platform's WhatsApp Cloud
     * API integration and its Marketing/Lead-Ads OAuth integration are
     * registered under the SAME Meta App. If they are ever split across
     * two different Meta Apps, this column would hold the wrong App's
     * secret for this endpoint and a dedicated field would be needed —
     * nothing in this codebase's schema currently distinguishes that
     * case, so it could not be verified from code alone.
     *
     * Bypass: app()->environment('local') only — local/dev convenience,
     * so a developer's own Meta App Secret does not need to be seeded
     * just to exercise this endpoint with hand-crafted test payloads. No
     * config-based off-toggle exists any more (this task removed it);
     * every other environment always verifies.
     *
     * When not bypassed:
     *   - A missing X-Hub-Signature-256 header is rejected.
     *   - An empty/unconfigured client_secret for provider='meta' (no
     *     row, or a row with a null client_secret) is treated as a
     *     misconfiguration and rejected (fail CLOSED, not open) — same
     *     reasoning as before this refactor: verifying "on" with nothing
     *     to verify against would silently accept any payload.
     *   - A signature that does not match is rejected.
     * Every rejection path logs a Log::warning() with the requester IP
     * and whether the header was present/well-formed (never the computed
     * or expected signature value, and never the secret itself), then
     * aborts with HTTP 403 — unchanged from the prior version, kept for
     * consistency with this controller's verify() method.
     */
    /**
     * @return array{phones: list<string>, wabas: list<string>}|null null = Meta's platform app signed it (or local
     *                                                                  dev): every entry is in scope
     */
    private function assertValidSignature(Request $request): ?array
    {
        if (app()->environment('local')) {
            return null;
        }

        $header = (string) $request->header('X-Hub-Signature-256', '');

        if ($header === '') {
            Log::warning('Meta webhook rejected: missing X-Hub-Signature-256 header.', [
                'ip' => $request->ip(),
            ]);

            abort(403, 'Missing webhook signature.');
        }

        // QA fixes (2026-10-14): Meta signs with the secret of the app the
        // number is subscribed through. A tenant that connected through its
        // OWN Meta app (Embedded Signup / its own credentials) is signed with
        // that app's secret, which used to be refused (403) — killing the
        // chatbot, journeys and delivery statuses for that tenant. The
        // candidates are the platform secret plus the stored app secrets of
        // the numbers / business accounts this payload names; a payload is
        // accepted only when one of them produced the signature.
        $platformSecret = (string) (SocialProviderConfig::findByProviderCached('meta')?->client_secret ?? '');
        $tenantSessions = $this->tenantAppSecretsFor($request);
        $secrets = array_values(array_unique(array_filter([
            $platformSecret,
            ...array_column($tenantSessions, 'secret'),
        ], fn (string $s) => $s !== '')));

        if ($secrets === []) {
            Log::warning('Meta webhook rejected: signature verification could not run — no Meta App Secret configured (social_provider_configs, provider=meta, client_secret is empty).', [
                'ip' => $request->ip(),
            ]);

            abort(403, 'Webhook signature verification is misconfigured.');
        }

        $valid = false;
        $matched = null;
        foreach ($secrets as $secret) {
            if (hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $header)) {
                $valid = true;
                $matched = $secret;
                break;
            }
        }

        if (! $valid) {
            Log::warning('Meta webhook rejected: X-Hub-Signature-256 signature mismatch.', [
                'ip' => $request->ip(),
                'header_present' => true,
                'header_length' => strlen($header),
            ]);

            abort(403, 'Invalid webhook signature.');
        }

        if ($platformSecret !== '' && hash_equals($platformSecret, (string) $matched)) {
            return null;
        }

        $mine = array_filter($tenantSessions, fn (array $s) => hash_equals($s['secret'], (string) $matched));

        return [
            'phones' => array_values(array_filter(array_column($mine, 'phone'))),
            'wabas' => array_values(array_filter(array_column($mine, 'waba'))),
        ];
    }

    /**
     * @param  array{phones: list<string>, wabas: list<string>}  $scope
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $value
     */
    private function inSignedScope(array $scope, array $entry, array $value): bool
    {
        $phone = $value['metadata']['phone_number_id'] ?? null;
        if ($phone !== null) {
            return in_array((string) $phone, $scope['phones'], true);
        }

        // Entries without a number (template status updates) are judged by their WhatsApp Business Account.
        return isset($entry['id']) && in_array((string) $entry['id'], $scope['wabas'], true);
    }

    /**
     * The tenants' own Meta app secrets for the phone numbers / WhatsApp Business
     * Accounts named in this (not yet verified) payload — candidates only; the
     * HMAC decides.
     *
     * @return list<array{secret: string, phone: ?string, waba: ?string}>
     */
    private function tenantAppSecretsFor(Request $request): array
    {
        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload)) {
            return [];
        }
        $phoneIds = [];
        $wabaIds = [];
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            if (isset($entry['id'])) {
                $wabaIds[] = (string) $entry['id'];
            }
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $id = $change['value']['metadata']['phone_number_id'] ?? null;
                if ($id !== null) {
                    $phoneIds[] = (string) $id;
                }
            }
        }
        if ($phoneIds === [] && $wabaIds === []) {
            return [];
        }

        return WhatsAppSession::query()
            ->where(fn ($q) => $q->whereIn('meta_phone_number_id', array_slice(array_unique($phoneIds), 0, 50))->orWhereIn('meta_waba_id', array_slice(array_unique($wabaIds), 0, 50)))
            ->whereNotNull('meta_app_secret')
            ->limit(50)
            ->get()
            ->map(fn (WhatsAppSession $s) => ['secret' => (string) $s->meta_app_secret, 'phone' => $s->meta_phone_number_id, 'waba' => $s->meta_waba_id])
            ->filter(fn (array $s) => $s['secret'] !== '')
            ->values()
            ->all();
    }

    private function fireDeliveredWebhook(int $accountId, string $wamid): void
    {
        $alert = PaymentAlert::where('account_id', $accountId)
            ->where('gateway_message_id', $wamid)
            ->first();

        if (! $alert) {
            // Not every WAMID belongs to a payment_alerts row (or the
            // status callback arrived before ProcessPaymentAlertJob
            // finished persisting it) — silently skip, not an error.
            //
            // [Bug fix, Phase 4 Task 9]: this lookup used to run AFTER the
            // redelivery claim below, so a 'delivered' callback that
            // overtook ProcessPaymentAlertJob's own gateway_message_id
            // write (a real race: the job persists the WAMID only after
            // the Graph call returns, and Meta's status callback is fired
            // from that same send) consumed the one-shot claim on a
            // guaranteed no-op. Meta's later, legitimate redelivery of the
            // SAME event then hit the spent claim and returned early, so
            // the tenant's 'message.delivered' webhook was never fired at
            // all -- silently, and permanently for that message.
            //
            // Returning before the claim is taken makes the miss free: the
            // claim is now spent only on a delivery that actually has a
            // row to report, which is the only case it was ever meant to
            // deduplicate.
            return;
        }

        // Meta delivers webhooks at least once, and this fired an outbound
        // 'message.delivered' webhook to the tenant on EVERY redelivery of
        // the same status event. Claimed once per WAMID so a retry is a
        // no-op for the tenant's own integration. Cache::add() is atomic
        // (it is the same claim-or-lose primitive BulkMessageCooldown
        // already relies on), and it is still taken BEFORE the only
        // side-effecting call below, so two concurrent redeliveries can
        // never both fire.
        if (! Cache::add(self::deliveredClaimKey($wamid), true, self::REDELIVERY_CLAIM_TTL_SECONDS)) {
            app(WebhookTally::class)->duplicates++;

            return;
        }

        WebhookDispatcher::fire($alert->account_id, 'message.delivered', [
            'id' => $alert->id,
            'account_id' => $alert->account_id,
            'recipient_phone' => $alert->recipient_phone,
            'customer_name' => $alert->customer_name,
            'amount' => (string) $alert->amount,
            'payment_ref' => $alert->payment_ref,
            'status' => 'delivered',
            'delivered_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * Correlates a 'failed' Meta status callback back to the
     * message_dispatch_logs row that produced this WAMID (chatbot/
     * template/journey sends — see MessageDispatchLog::record()'s new
     * $gatewayMessageId parameter) and updates that row to status =
     * 'failed' with Meta's own error detail, so it surfaces correctly in
     * Analytics/Message Logs instead of staying 'sent' forever despite
     * Meta having rejected it after the fact.
     *
     * Deliberately does NOT touch payment_alerts here — that table has
     * its own, pre-existing gateway_message_id/status handling
     * (untouched by this method) and fireDeliveredWebhook() above already
     * has sole responsibility for it.
     *
     * Silently returns if no row matches (not every WAMID belongs to a
     * message_dispatch_logs row — e.g. it may belong to payment_alerts
     * instead, or predate this column existing) or if the row is already
     * 'failed' (idempotent against Meta's at-least-once webhook
     * redelivery).
     */
    private function correlateFailedStatus(int $accountId, string $wamid, ?array $errors): void
    {
        // Scoped to the tenant the phone_number_id resolved to: an
        // unmatched or foreign WAMID can then never mutate another
        // tenant's dispatch row.
        $log = MessageDispatchLog::where('account_id', $accountId)
            ->where('gateway_message_id', $wamid)
            ->first();

        if (! $log || $log->status === 'failed') {
            return;
        }

        $log->update([
            'status' => 'failed',
            'error_reason' => $errors[0]['title'] ?? $errors[0]['message'] ?? 'Meta reported this message as failed.',
        ]);
    }

    /**
     * Step 4 (Click-to-WhatsApp Ads) addition: $contacts is the sibling
     * value.contacts[] array from the same webhook payload (WhatsApp
     * Cloud API sends the sender's profile name there, keyed by wa_id) —
     * used only to enrich a captured CTWA lead's lead_name; unrelated to
     * chatbot routing below.
     *
     * @param array<int, array<string, mixed>> $messages
     * @param array<int, array<string, mixed>> $contacts
     */
    private function handleInboundMessages(?string $phoneNumberId, array $messages, array $contacts = []): void
    {
        if (! $phoneNumberId) {
            Log::warning('Meta webhook delivered inbound message(s) with no phone_number_id in metadata — cannot resolve tenant.');

            return;
        }

        $accountId = $this->resolveAccountId($phoneNumberId);

        if (! $accountId) {
            Log::warning("Meta webhook: no WhatsAppSession matches phone_number_id {$phoneNumberId} — inbound message(s) dropped.");

            return;
        }

        foreach ($messages as $message) {
            $from = $message['from'] ?? null;
            $type = $message['type'] ?? null;

            if (! $from) {
                continue;
            }

            // Step 4 (Click-to-WhatsApp Ads): a message carrying a
            // `referral` object is the first inbound message after a
            // user tapped a CLICK_TO_WHATSAPP ad — [Hypothesis],
            // documented WhatsApp Cloud API behavior (message.referral,
            // not nested under `context`). Captured BEFORE the
            // text-only/interactive gate below since referral can in
            // principle accompany any inbound message type, and
            // regardless of type this must still fall through to the
            // Chatbot/Journey engine afterward exactly as before.
            $referral = $message['referral'] ?? null;

            if (! empty($referral)) {
                [$captureLead, $crmLead] = $this->captureCtwaLead($accountId, $from, $message, $contacts);

                // Phase 10 Task 1 — ad attribution for this referral, on the
                // tenant that owns the receiving number (resolved above from
                // phone_number_id, never from the ad id). Best-effort: the
                // webhook's own behaviour is unchanged if it cannot be written.
                $wamidForAttribution = $message['id'] ?? null;

                if (is_string($wamidForAttribution) && $wamidForAttribution !== '' && is_array($referral)) {
                    AdAttributionService::quietly('referral', $accountId, fn () => app(AdAttributionService::class)->recordReferral(
                        $accountId,
                        AdAttribution::PROVIDER_META,
                        AdAttribution::CHANNEL_WHATSAPP_CTWA,
                        $wamidForAttribution,
                        (string) $from,
                        $referral,
                        $this->resolveSessionId($phoneNumberId),
                        $captureLead,
                        $crmLead,
                    ));
                }
            }

            // Module 5 (No-Code WhatsApp Journey Builder) widening: a
            // 'question' node with input_type buttons/list sends an
            // interactive message, so the customer's ANSWER arrives as
            // type='interactive', not 'text'. Previously this whole type
            // was dropped before reaching ChatbotEngineService — now the
            // button/list reply's title (or id, if no title) is flattened
            // into a plain string and passed through the SAME
            // handleInboundMessage(string $incomingMessage) signature
            // chatbot_rules already used for plain text, so
            // WhatsAppJourneyEngine (and, unaffected, chatbot_rules
            // matching for ordinary text) needs no separate code path.
            // Every OTHER non-text type (image, audio, location, ...) is
            // still dropped exactly as before.
            $body = match ($type) {
                'text' => (string) ($message['text']['body'] ?? ''),
                'interactive' => (string) (
                    $message['interactive']['button_reply']['title']
                    ?? $message['interactive']['list_reply']['title']
                    ?? $message['interactive']['button_reply']['id']
                    ?? $message['interactive']['list_reply']['id']
                    ?? ''
                ),
                default => null,
            };

            // 2026-10-19 — a shared location, or the address form's answer, goes to a journey
            // waiting at a Request Location / Request Address node (and only there; for anyone
            // else it stays an inbox-only message as before).
            $richReply = self::richReply((string) $type, $message);
            if ($richReply !== null && ! app(\App\Services\WhatsApp\WhatsAppJourneyEngine::class)->awaitsRichReply($accountId, (string) $from)) {
                $richReply = null;
            }

            // QA fixes (2026-10-14): every customer message is kept in the WhatsApp
            // inbox — media / location / contacts as a short label with the caption.
            $wamidForInbox = $message['id'] ?? null;
            $inboxText = $body ?? self::inboxLabel((string) $type, $message);
            if ($richReply !== null) {
                $inboxText = $type === 'location' ? $inboxText : '[Address shared]';
                $body = $richReply;
            }
            if ($inboxText !== null && trim($inboxText) !== '') {
                $senderName = null;
                foreach ($contacts as $contact) {
                    if (($contact['wa_id'] ?? null) === $from) {
                        $senderName = $contact['profile']['name'] ?? null;
                    }
                }
                $recorded = app(\App\Services\WhatsApp\WhatsAppInbox::class)->recordInbound(
                    $accountId, (string) $from, $inboxText, $body !== null && $richReply === null ? 'text' : (string) $type, $senderName,
                    is_string($wamidForInbox) && $wamidForInbox !== '' ? 'wamid:'.$wamidForInbox : null,
                );
                if ($recorded !== null && empty($referral)) {
                    app(\App\Services\Crm\InboundWhatsAppLeads::class)->maybeCreate($accountId, (string) $from, $senderName);
                }
            }

            if ($body === null) {
                Log::debug('Meta webhook: unsupported inbound message type not matched against chatbot rules/journeys.', [
                    'account_id' => $accountId,
                    'type' => $type,
                ]);

                continue;
            }

            if (trim($body) === '') {
                continue;
            }

            // [Bug fix, Phase 4 Task 4]: Meta delivers inbound-message
            // webhooks AT LEAST once. Nothing guarded this call, so a
            // redelivery of the same message ran the chatbot/journey
            // engine again -- sending the customer a duplicate auto-reply
            // and charging the tenant's quota a second time for it.
            // captureCtwaLead() above was already redelivery-safe (it
            // upserts on this same WAMID), which is precisely why this
            // omission was easy to miss.
            //
            // The claim is taken HERE rather than at the top of the loop
            // so that lead capture keeps its existing, idempotent
            // behaviour untouched, and only the side-effecting send is
            // protected. A message with no id cannot be claimed and is
            // processed as before rather than dropped.
            //
            // Phase 7 Task 3 — the claim is now DURABLE: the WAMID is the
            // event key of an inbound_message_events row whose unique index
            // decides (InboundEventGate, inside ChatbotEngineService). It
            // replaces the former 24 h Cache::add() claim, which did not
            // survive a cache flush or a cache store shared by nobody.
            $wamid = $message['id'] ?? null;

            app(ChatbotEngineService::class)->handleInboundMessage(
                $accountId,
                $from,
                $body,
                $referral,
                InboundMessageEvent::PROVIDER_META,
                is_string($wamid) && $wamid !== '' ? 'wamid:'.$wamid : null,
            );
        }
    }

    /**
     * 2026-10-19 — a location message as "[Location] {json}", or the WhatsApp address form's
     * answer (interactive nfm_reply, name address_message) as "[Address] {json}" -- the shape
     * WhatsAppJourneyEngine::captureRichReply() reads. Null for anything else.
     */
    private static function richReply(string $type, array $message): ?string
    {
        if ($type === 'location' && isset($message['location']['latitude'], $message['location']['longitude'])) {
            $location = array_intersect_key($message['location'], array_flip(['latitude', 'longitude', 'name', 'address']));

            return '[Location] '.json_encode($location, JSON_UNESCAPED_UNICODE);
        }

        $nfm = $message['interactive']['nfm_reply'] ?? null;
        if ($type === 'interactive' && is_array($nfm) && ($nfm['name'] ?? null) === 'address_message') {
            $fields = json_decode((string) ($nfm['response_json'] ?? ''), true);
            $fields = is_array($fields['values'] ?? null) ? $fields['values'] : $fields;

            return is_array($fields) ? '[Address] '.json_encode($fields, JSON_UNESCAPED_UNICODE) : null;
        }

        return null;
    }

    /** QA fixes (2026-10-14): a short inbox label for a non-text message, with its caption when it has one. */
    private static function inboxLabel(string $type, array $message): ?string
    {
        $labels = ['image' => '[Image]', 'video' => '[Video]', 'audio' => '[Voice message]', 'document' => '[Document]', 'sticker' => '[Sticker]', 'location' => '[Location]', 'contacts' => '[Contact]', 'button' => null];
        if ($type === 'button') {
            return (string) ($message['button']['text'] ?? '') ?: null;
        }
        if (! array_key_exists($type, $labels)) {
            return null;
        }
        $caption = (string) ($message[$type]['caption'] ?? $message[$type]['filename'] ?? '');

        return trim($labels[$type].' '.$caption);
    }

    /**
     * QA fixes (2026-10-14) — Meta's verdict on a submitted template
     * (field message_template_status_update): APPROVED makes it sendable,
     * REJECTED / PAUSED / DISABLED take it out of use, and the client is told.
     *
     * @param array<string, mixed> $value
     */
    private function handleTemplateStatus(array $value, string $wabaId): void
    {
        // Only the templates of the WhatsApp Business Account the event is about.
        $accountIds = WhatsAppSession::query()->where('meta_waba_id', $wabaId)->pluck('account_id');
        if ($wabaId === '' || $accountIds->isEmpty()) {
            return;
        }
        $name = (string) ($value['message_template_name'] ?? '');
        $event = strtoupper((string) ($value['event'] ?? ''));
        $language = $value['message_template_language'] ?? null;
        if ($name === '' || ! in_array($event, \App\Models\MessageTemplate::META_STATUSES, true)) {
            return;
        }

        $templates = \App\Models\MessageTemplate::query()->where('meta_template_name', $name)->whereIn('account_id', $accountIds)
            ->when($language, fn ($q) => $q->where(fn ($w) => $w->whereNull('language')->orWhere('language', $language)))
            ->get();
        foreach ($templates as $template) {
            app(\App\Services\Templates\TemplateService::class)->applyMetaStatus($template, $event, (string) ($value['reason'] ?? ''));
        }
    }

    /**
     * Step 4 (Click-to-WhatsApp Ads) — Inbound Referral Lead Capture.
     * Creates/upserts a Lead row (provider = 'whatsapp_ctwa') BEFORE
     * control passes to the Chatbot engine, per this step's explicit
     * instruction. Upserted on provider_lead_id = the inbound message's
     * WAMID (message.id) for the same redelivery-safety guarantee
     * MetaLeadWebhookHandler relies on for Lead Ads leads (leads.
     * provider_lead_id is a unique index) — a Meta webhook retry of the
     * SAME message therefore updates the same row instead of creating a
     * duplicate. Deliberately does NOT also run
     * Lead::isDuplicatePhoneWithin24Hours() — that guard exists to
     * collapse repeat FORM submissions from the same person; a CTWA
     * referral is an individual ad-click attribution event, and
     * intentionally allowed to recur (e.g. the same person clicking a
     * different ad, or messaging again days later).
     *
     * Phase 10 Task 1 — returns the capture row and its CRM lead (either may
     * be null) so the caller can attribute the referral; behaviour unchanged.
     *
     * @param array<string, mixed> $message
     * @param array<int, array<string, mixed>> $contacts
     * @return array{0: \App\Models\Lead|null, 1: \App\Models\CrmLead|null}
     */
    private function captureCtwaLead(int $accountId, string $from, array $message, array $contacts): array
    {
        $referral = $message['referral'] ?? [];
        $wamid = $message['id'] ?? null;

        if (! $wamid) {
            Log::warning('Meta webhook: CTWA referral message had no WAMID — cannot upsert Lead safely, skipped.', [
                'account_id' => $accountId,
            ]);

            return [null, null];
        }

        $normalizedPhone = PhoneNumberNormalizer::normalize($from);

        $leadName = null;
        foreach ($contacts as $contact) {
            if (($contact['wa_id'] ?? null) === $from) {
                $leadName = $contact['profile']['name'] ?? null;
                break;
            }
        }

        // [Security fix, Phase 4 Task 9 -- tenant isolation]: the upsert
        // below matches on provider_lead_id ALONE while carrying
        // account_id in its UPDATE payload, so an existing row for this
        // id belonging to a DIFFERENT tenant would be silently
        // re-parented to this one -- taking lead_name/lead_phone/ad_id
        // with it, i.e. moving another tenant's contact PII across the
        // boundary and removing the lead from their CRM.
        //
        // Both sibling correlations in this controller
        // (correlateFailedStatus/fireDeliveredWebhook) already constrain
        // on account_id for exactly this reason; this one did not. The
        // docblock above argued the global unique index on
        // provider_lead_id made it safe, but that uniqueness is precisely
        // what turns a would-be duplicate INSERT into a cross-tenant
        // UPDATE.
        //
        // Fixed by refusing the write rather than by scoping the match
        // key: leads.provider_lead_id is globally unique, so matching on
        // (account_id, provider_lead_id) would turn the collision into an
        // unhandled 23000 -- a 500 that Meta would retry indefinitely.
        // Making that index composite is the proper repair and needs a
        // migration, which is out of this task's scope; this check closes
        // the isolation hole with no schema change and leaves the
        // same-tenant upsert path byte-identical.
        $existing = Lead::where('provider_lead_id', (string) $wamid)->first();

        if ($existing && (int) $existing->account_id !== $accountId) {
            Log::warning('Meta webhook: CTWA referral WAMID already belongs to another account — refusing to re-parent the lead.', [
                'account_id' => $accountId,
                'wamid' => $wamid,
            ]);

            return [null, null];
        }

        $lead = Lead::updateOrCreate(
            ['provider_lead_id' => (string) $wamid],
            [
                'account_id' => $accountId,
                'provider' => 'whatsapp_ctwa',
                'ad_id' => $referral['source_id'] ?? null,
                'lead_name' => $leadName,
                'lead_phone' => $normalizedPhone !== '' ? $normalizedPhone : $from,
                'raw_field_data' => $referral,
            ]
        );

        /*
         * Phase 6 CRM Hardening (Issue 6) — the WhatsApp source.
         *
         * THIS IS THE CODEBASE'S ONLY INBOUND WHATSAPP LEAD-CREATION
         * EVENT, which is why `whatsapp` is wired here and nowhere else:
         * a click-to-WhatsApp referral is a real person starting a real
         * conversation with the tenant, and this method already exists
         * to record exactly that. No QR/Baileys code is touched, no
         * second messaging path is created, and this adds nothing to the
         * ordinary inbound-message path — only to the CTWA branch that
         * was already capturing a Lead.
         *
         * linkQuietly for the same reason as the other two capture
         * sites: this runs inside Meta's webhook, which retries on any
         * non-2xx.
         */
        $crmLead = app(CaptureLeadLinker::class)->linkQuietly($lead);

        return [$lead, $crmLead];
    }
}
