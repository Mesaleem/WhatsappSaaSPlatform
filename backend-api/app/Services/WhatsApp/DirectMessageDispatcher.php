<?php

namespace App\Services\WhatsApp;

use App\Models\Account;
use App\Models\MessageDispatchLog;
use App\Services\Messaging\MessageQuotaService;
use App\Services\PaymentAlerts\PaymentAlertDispatcher;
use App\Support\PhoneNumberNormalizer;
use App\Support\WhatsAppMediaPayloadBuilder;
use RuntimeException;

/**
 * Developer API Platform for WhatsApp Group Creation & Unified
 * Messaging -- requirement 3's individual-recipient text/media path
 * (message_type 'text'|'template' -- 'template' stays on the existing
 * TemplateMessageDispatcher, unchanged; see
 * Api\V1\UnifiedMessageController). Deliberately a NEW, separate class
 * rather than an extension of TemplateMessageDispatcher: that class's
 * entire contract (missing-variable checks, template lookup,
 * TemplateRenderer::render()) is template-specific and does not apply
 * here, and every existing caller of TemplateMessageDispatcher::dispatch()
 * (MessageTemplateController, Api\V1\TemplateMessageController) is left
 * completely untouched by adding this sibling.
 *
 * Mirrors that class's overall shape (account/subscription/connection
 * checks, MessageDispatchLog::record() at every terminal branch,
 * unconditional used_messages increment on a confirmed successful send)
 * so a text/media send costs and logs identically to a template send.
 */
class DirectMessageDispatcher
{
    /**
     * @param array<string, mixed> $content For messageType 'text': ['body' => string].
     *        For messageType 'media': ['media_type','url','caption'?,'filename'?] (see WhatsAppMediaPayloadBuilder).
     * @return array{status: 'sent'|'failed'|'disconnected'|'not_found'|'quota_exhausted', message?: string, dispatch_log_id?: int}
     */
    public static function dispatch(
        int $accountId,
        string $recipientPhone,
        string $messageType,
        array $content,
        string $source = 'api',
        ?int $apiKeyId = null,
        // The WhatsApp number to send from (a linked number of this account). Null = the account's default number.
        ?int $senderNumberId = null,
    ): array {
        $account = Account::with(['currentSubscription', 'whatsAppSession'])->find($accountId);

        if (! $account) {
            return ['status' => 'not_found', 'message' => 'Account not found.'];
        }

        if (! $account->hasActiveSubscription()) {
            MessageDispatchLog::record($accountId, $source, $recipientPhone, success: false, errorReason: 'No active subscription or quota exhausted.', apiKeyId: $apiKeyId, referenceType: $messageType);

            return ['status' => 'quota_exhausted', 'message' => $account->quotaExhaustedMessage()];
        }

        // 2026-10-17 -- Meta plans: a free-text message is a service message on the message wallet.
        if (! app(\App\Services\Messaging\MessageQuotaService::class)->walletCovers($account->currentSubscription, 1, 'service')) {
            MessageDispatchLog::record($accountId, $source, $recipientPhone, success: false, errorReason: 'Message wallet balance too low.', apiKeyId: $apiKeyId, referenceType: $messageType);

            return ['status' => 'quota_exhausted', 'message' => $account->quotaExhaustedMessage()];
        }

        if (PaymentAlertDispatcher::isWhatsAppDisconnected($account, $senderNumberId)) {
            MessageDispatchLog::record($accountId, $source, $recipientPhone, success: false, errorReason: 'WhatsApp account is disconnected.', apiKeyId: $apiKeyId, referenceType: $messageType);

            return ['status' => 'disconnected', 'message' => 'WhatsApp account is disconnected. Please connect your device first.'];
        }

        $normalizedPhone = PhoneNumberNormalizer::normalize($recipientPhone);
        if ($normalizedPhone === '') {
            $msg = "Recipient phone number '{$recipientPhone}' is not a valid number after normalization.";
            MessageDispatchLog::record($accountId, $source, $recipientPhone, success: false, errorReason: $msg, apiKeyId: $apiKeyId, referenceType: $messageType);

            return ['status' => 'failed', 'message' => $msg];
        }

        try {
            $driver = WhatsAppEngineFactory::make($account, $senderNumberId);
        } catch (RuntimeException $e) {
            MessageDispatchLog::record($accountId, $source, $normalizedPhone, success: false, errorReason: $e->getMessage(), apiKeyId: $apiKeyId, referenceType: $messageType);

            return ['status' => 'failed', 'message' => $e->getMessage()];
        }

        $engineType = $account->currentSubscription?->engine_type;

        if ($messageType === 'text') {
            $body = (string) ($content['body'] ?? '');
            $result = $driver->sendMessage($normalizedPhone, $body, []);
            $preview = $body;
        } else {
            try {
                [$driverMessage, $metaData] = WhatsAppMediaPayloadBuilder::build($engineType, $content);
            } catch (\App\Support\Security\UnsafeOutboundUrlException $e) {
                $msg = 'The media URL was refused: '.$e->getMessage();
                MessageDispatchLog::record($accountId, $source, $normalizedPhone, success: false, errorReason: $msg, apiKeyId: $apiKeyId, referenceType: $messageType, hasMedia: true, mediaUrl: $content['url'] ?? null);

                return ['status' => 'failed', 'message' => $msg];
            }

            $result = $driver->sendMessage($normalizedPhone, $driverMessage, $metaData);
            $preview = $content['caption'] ?? '['.($content['media_type'] ?? 'media').']';
        }

        if (empty($result['success'])) {
            $msg = $result['error'] ?? 'The WhatsApp engine rejected the message.';
            MessageDispatchLog::record($accountId, $source, $normalizedPhone, success: false, errorReason: $msg, apiKeyId: $apiKeyId, referenceType: $messageType, messagePreview: $preview);

            return ['status' => 'failed', 'message' => $msg];
        }

        // Phase 5 Task 2 -- this used to be an inline copy of
        // TemplateMessageDispatcher's lock-then-increment block (one of
        // four verbatim copies the Task 1 audit found). That whole block,
        // unchanged in behaviour, now lives in
        // MessageQuotaService::consume(), so this path holds no quota
        // logic of its own at all -- no counter arithmetic, no row lock,
        // no plan-limit reads. UnifiedQuotaAndCapabilityTest asserts that
        // none of it creeps back in.
        //
        // consume(), NOT reserve(), deliberately: the message is already
        // on WhatsApp by this line, so the counter must record it
        // unconditionally -- refusing here would make used_messages lie.
        // That is byte-identical to the previous behaviour, including
        // staying unconditional on billing_model. Moving this to a
        // reserve-before-send gate would change when a send is refused
        // and is explicitly Task 3's decision, not this one's.
        $subscription = $account->currentSubscription;
        if ($subscription) {
            app(MessageQuotaService::class)->consume($subscription, 1);
        }

        // [Bug fix, disclosed]: same has_media/media_url root cause as
        // TemplateMessageDispatcher::dispatch() -- see MessageDispatchLog::
        // record()'s own docblock. $messageType is only ever 'text' or
        // 'media' here (see this method's own param docblock), so
        // "not text" is an exact, not approximate, has-attachment check.
        // $content['url'] is the caller-supplied media URL itself (see
        // this method's own @param docblock) -- used directly rather
        // than digging it back out of $metaData, whose shape differs
        // per engine (qr: top-level media_url; meta: nested under
        // {type: {link: ...}}) — see WhatsAppMediaPayloadBuilder::build().
        $log = MessageDispatchLog::record($accountId, $source, $normalizedPhone, success: true, apiKeyId: $apiKeyId, referenceType: $messageType, messagePreview: $preview, gatewayMessageId: $result['message_id'] ?? null, hasMedia: $messageType !== 'text', mediaUrl: $messageType !== 'text' ? ($content['url'] ?? null) : null);

        return ['status' => 'sent', 'dispatch_log_id' => $log->id];
    }
}
