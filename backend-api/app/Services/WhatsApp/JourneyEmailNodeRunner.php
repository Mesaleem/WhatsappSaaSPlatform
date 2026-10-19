<?php

namespace App\Services\WhatsApp;

use App\Models\MailLog;
use App\Models\WhatsAppFlowSession;
use App\Services\Auth\AccountMailer;
use Throwable;

/**
 * Runs a journey's Email node (2026-10-19): one plain email -- e.g. "new lead: {{customer_name}}"
 * to the business's own team -- through the platform's mail settings (Super Admin → Mail
 * Settings). Variables work in To, Subject and Body. Runs on the journeys worker (a slow mail
 * server never holds up a WhatsApp reply).
 *
 * Limits: at most MAX_RECIPIENTS addresses per node, and MAX_PER_ACCOUNT_PER_DAY journey emails per
 * account, so a journey can never be used to send bulk email through the platform's mail server.
 * Every email is written to mail_logs (template_slug 'journey_email').
 */
class JourneyEmailNodeRunner
{
    public const LOG_SLUG = 'journey_email';

    public const MAX_RECIPIENTS = 5;

    public const MAX_PER_ACCOUNT_PER_DAY = 300;

    public function __construct(private readonly AccountMailer $mailer)
    {
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array{recipients: int}
     *
     * @throws JourneyStepFailed
     */
    public function run(WhatsAppFlowSession $session, array $node): array
    {
        $nodeId = (string) ($node['id'] ?? '');
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $context = is_array($session->context_data) ? $session->context_data : [];
        $varSystem = JourneyActionConfig::systemVariables($session->phone_number, (int) $session->account_id, (int) $session->flow_id, (int) $session->id);
        $render = static fn (string $key): string => trim(JourneyActionConfig::renderText((string) ($data[$key] ?? ''), $context, $varSystem));

        $recipients = array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;]+/', $render('to')) ?: []))));
        if ($recipients === []) {
            throw new JourneyStepFailed("Node '{$nodeId}' (email): the recipient is empty once its variables are filled in.", 'invalid_configuration', false);
        }
        if (count($recipients) > self::MAX_RECIPIENTS) {
            throw new JourneyStepFailed("Node '{$nodeId}' (email): at most ".self::MAX_RECIPIENTS.' recipients are allowed.', 'invalid_configuration', false);
        }
        foreach ($recipients as $to) {
            if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
                throw new JourneyStepFailed("Node '{$nodeId}' (email): '".mb_substr($to, 0, 80)."' is not a valid email address.", 'invalid_configuration', false);
            }
        }

        $subject = mb_substr(str_replace(["\r", "\n"], ' ', $render('subject')), 0, 200);
        $body = $render('body');
        if ($subject === '' || $body === '') {
            throw new JourneyStepFailed("Node '{$nodeId}' (email): the subject or body is empty once its variables are filled in.", 'invalid_configuration', false);
        }

        if (! $this->mailer->isConfigured()) {
            throw new JourneyStepFailed("Node '{$nodeId}' (email): email is not set up on this platform yet (Super Admin → Mail Settings).", 'invalid_configuration', false);
        }

        $sentToday = MailLog::query()->where('account_id', $session->account_id)->where('template_slug', self::LOG_SLUG)->where('created_at', '>=', now()->startOfDay())->count();
        if ($sentToday + count($recipients) > self::MAX_PER_ACCOUNT_PER_DAY) {
            throw new JourneyStepFailed("Node '{$nodeId}' (email): today's limit of ".self::MAX_PER_ACCOUNT_PER_DAY.' journey emails is reached; it will be retried later.', 'quota_failure', true);
        }

        $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;color:#0f172a">'.nl2br(e($body)).'</div>';

        $failed = 0;
        foreach ($recipients as $to) {
            $sent = $this->mailer->sendHtml($to, $subject, $html);
            $failed += $sent ? 0 : 1;
            try {
                MailLog::query()->create([
                    'template_slug' => self::LOG_SLUG,
                    'account_id' => $session->account_id,
                    'recipient_email' => $to,
                    'subject' => $subject,
                    'status' => $sent ? 'sent' : 'failed',
                    'sent_at' => $sent ? now() : null,
                ]);
            } catch (Throwable) {
                // The log is best effort; the email itself already went (or not).
            }
        }

        if ($failed === count($recipients)) {
            throw new JourneyStepFailed("Node '{$nodeId}' (email): the mail server did not accept the email; it will be retried.", 'provider_failure', true);
        }

        return ['recipients' => count($recipients) - $failed];
    }
}
