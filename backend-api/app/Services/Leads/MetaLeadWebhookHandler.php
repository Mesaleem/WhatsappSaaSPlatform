<?php

namespace App\Services\Leads;

use App\Support\MetaGraph;

use App\Models\Account;
use App\Models\CrmLeadSetting;
use App\Services\Mail\SystemMailer;
use App\Models\Lead;
use App\Models\SocialAccount;
use App\Services\Crm\CaptureLeadLinker;
use App\Services\SocialAuth\Exceptions\ProviderRequestFailed;
use App\Services\SocialAuth\Exceptions\SocialConnectionException;
use App\Services\SocialAuth\SocialConnectionService;
use App\Services\SocialAuth\WebhookAssetResolver;
use App\Services\WhatsApp\DirectMessageDispatcher;
use App\Support\PhoneNumberNormalizer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Social Media Marketing & Meta Ads Automation Expansion — Phase 2.
 * Instant Lead Bridge: turns one `leadgen` change from a Meta webhook
 * entry into a persisted Lead row, then fires two WhatsApp sends.
 *
 * DELIBERATELY SYNCHRONOUS, not queued — same call-site shape as
 * MetaWebhookController::handle() (this codebase's only other webhook
 * processor), and "Instant" is this feature's own stated design intent.
 * DISCLOSED TRADE-OFF: this does up to three outbound HTTP calls (one
 * Graph API fetch, two WhatsApp sends) inside the webhook request, which
 * risks Meta timing out and retrying the delivery. That retry is made
 * SAFE (not just harmless) by `leads.provider_lead_id` being unique —
 * see handle()'s early-exit below — but a production deployment should
 * still move this behind a queued job (ProcessPaymentAlertJob is the
 * existing template for that) once lead volume matters enough for
 * webhook latency to be a real risk.
 *
 * The client's alert number is configured per account and defaults to Primary Phone.
 *
 * DISCLOSED LIMITATION: Meta Lead Ads forms can rename/relabel their
 * fields freely, so mapping Graph API `field_data` entries to
 * name/phone/email is a best-effort match on the field's `name` key
 * (containing "phone"/"name"/"email") rather than a guaranteed schema.
 * `raw_field_data` on the Lead row always keeps everything verbatim so
 * no data is lost even when this heuristic misses a custom field.
 */
class MetaLeadWebhookHandler
{
    private const API_VERSION = MetaGraph::VERSION;

    /**
     * Phase 5 P5-A -- the message_dispatch_logs.source written for both
     * WhatsApp sends this handler makes (tenant notice + lead welcome).
     */
    public const DISPATCH_SOURCE = 'meta_lead_ads';

    /**
     * @param array<string, mixed> $entry One element of the webhook
     *        payload's top-level `entry` array (see SocialWebhookController).
     */
    public function handle(array $entry): void
    {
        foreach ($entry['changes'] ?? [] as $change) {
            if (($change['field'] ?? null) !== 'leadgen') {
                continue;
            }

            $this->handleLeadgenChange($change['value'] ?? []);
        }
    }

    /**
     * @param array<string, mixed> $value
     */
    private function handleLeadgenChange(array $value): void
    {
        $this->processLeadgen($value, null);
    }

    /**
     * QA fixes (2026-10-14) — leads:retry-pending: fetch a kept lead again.
     * Returns true when it is resolved (captured, a duplicate, or given up).
     */
    public function retryPending(\App\Models\PendingLeadgen $pending): bool
    {
        if ($pending->created_at !== null && $pending->created_at->lt(now()->subDays(89))) {
            // Meta keeps a lead for 90 days; past that it cannot be read any more.
            $pending->forceFill(['resolved_at' => now(), 'last_error' => 'Given up: older than Meta keeps leads (90 days).'])->save();

            return true;
        }

        return $this->processLeadgen((array) $pending->payload, $pending);
    }

    /** @param array<string, mixed> $value */
    private function processLeadgen(array $value, ?\App\Models\PendingLeadgen $pending): bool
    {
        $leadgenId = $value['leadgen_id'] ?? null;
        $pageId = $value['page_id'] ?? null;

        if (! $leadgenId || ! $pageId) {
            Log::warning('MetaLeadWebhookHandler: leadgen change missing leadgen_id/page_id.', ['value' => $value]);

            return true;
        }

        // Technical redelivery guard — see the leads migration's docblock.
        // Cheap, and runs before any external HTTP call.
        if (Lead::where('provider_lead_id', $leadgenId)->exists()) {
            $pending?->forceFill(['resolved_at' => now()])->save();

            return true;
        }

        // Phase 9 Task 2.2 — the Page's owner is resolved without guessing:
        // a Page connected by more than one account is not processed
        // (logged + audited for manual resolution) instead of being given
        // to an arbitrary tenant. See WebhookAssetResolver.
        $resolution = app(WebhookAssetResolver::class)->resolve('meta', 'facebook_page', (string) $pageId, 'leadgen', ['leadgen_id' => (string) $leadgenId]);
        $socialAccount = $resolution['account'];

        if ($resolution['status'] === WebhookAssetResolver::AMBIGUOUS) {
            return false;
        }

        if (! $socialAccount) {
            Log::warning("MetaLeadWebhookHandler: no tenant has Page {$pageId} connected — lead dropped.", [
                'leadgen_id' => $leadgenId,
            ]);

            return true;
        }

        $account = Account::findCached($socialAccount->account_id);

        if (! $account) {
            Log::warning("MetaLeadWebhookHandler: SocialAccount#{$socialAccount->id} points at a missing Account.");

            return true;
        }

        $fieldData = $this->fetchLeadFieldData($leadgenId, $socialAccount);

        if ($fieldData === null) {
            // fetchLeadFieldData() already logged the specific failure. QA fixes
            // (2026-10-14): the lead is KEPT and fetched again (leads:retry-pending)
            // — the webhook answered 200, so Meta will never send it again.
            $this->keepForRetry($account, $socialAccount, (string) $leadgenId, $value, $pending);

            return false;
        }
        $pending?->forceFill(['resolved_at' => now(), 'last_error' => null])->save();

        $extracted = $this->extractFields($fieldData);
        $normalizedPhone = $extracted['phone'] !== null ? PhoneNumberNormalizer::normalize($extracted['phone']) : '';

        if ($normalizedPhone !== '' && Lead::isDuplicatePhoneWithin24Hours($account->id, $normalizedPhone)) {
            Log::info("MetaLeadWebhookHandler: duplicate lead phone for account #{$account->id} within 24h — skipped.", [
                'leadgen_id' => $leadgenId,
            ]);

            return true;
        }

        $lead = Lead::create([
            'account_id' => $account->id,
            'social_account_id' => $socialAccount->id,
            'provider' => 'meta',
            'provider_lead_id' => (string) $leadgenId,
            'form_id' => $value['form_id'] ?? null,
            'ad_id' => $value['ad_id'] ?? null,
            'lead_name' => $extracted['name'],
            'lead_phone' => $normalizedPhone !== '' ? $normalizedPhone : null,
            'lead_email' => $extracted['email'],
            'raw_field_data' => $fieldData,
        ]);

        /*
         * Phase 6 CRM Hardening (Issue 5) — promote this capture into
         * the CRM as a `meta_ad` lead. Deliberately placed AFTER the
         * capture row is committed and BEFORE the two WhatsApp sends, so
         * the CRM record exists even if a send later fails.
         *
         * linkQuietly, never link: this handler is synchronous inside a
         * Meta webhook and Meta retries any non-2xx response, so an
         * exception escaping here would turn an already-persisted
         * capture into an endless redelivery loop. A CRM failure is
         * logged and the row stays unlinked for the backfill to pick up;
         * every line of the existing capture and notify behaviour below
         * is unchanged.
         */
        app(CaptureLeadLinker::class)->linkQuietly($lead);

        // QA fixes (2026-10-14): a lead-form lead is attributed to its ad, like a
        // click-to-WhatsApp referral — it counts in the Ads dashboard's leads and
        // its conversion value can be set.
        if (! empty($value['ad_id'])) {
            \App\Services\Ads\AdAttributionService::quietly('lead_form', $account->id, fn () => app(\App\Services\Ads\AdAttributionService::class)->recordReferral(
                $account->id,
                \App\Models\AdAttribution::PROVIDER_META,
                \App\Models\AdAttribution::CHANNEL_META_LEAD_FORM,
                'leadgen:'.$leadgenId,
                $normalizedPhone,
                ['source_type' => 'ad', 'source_id' => (string) $value['ad_id']],
                null,
                $lead,
                \App\Models\CrmLead::query()->where('capture_lead_id', $lead->id)->first(),
            ));
        }

        // QA fixes (2026-10-14): the automatic welcome / tenant alert are part of the
        // social & ads features — not sent once the plan no longer includes them
        // (the lead itself is still kept, nothing is lost).
        // Plan clients only: an account on a module checklist (no plan) keeps its old behaviour.
        $access = app(\App\Services\Access\AccessControlService::class);
        if ($account->modules_from_plan && ! $access->canTenant($account, 'social') && ! $access->canTenant($account, 'ads')) {
            return true;
        }

        // Email only on first capture. A WhatsApp retry must not resend it.
        try {
            $email = CrmLeadSetting::for($account->id)->metaEmail($account);
            if ($email) {
                $mailer = app(SystemMailer::class);
                $mailer->sendLater('account.alert', $email, [
                    'name' => $account->company_name,
                    'company_name' => $account->company_name,
                    'alert_title' => 'New Meta lead',
                    'alert_message' => sprintf('Name: %s | Phone: %s | Email: %s',
                        $lead->lead_name ?: 'N/A', $lead->lead_phone ?: 'N/A', $lead->lead_email ?: 'N/A'),
                    'action_label' => 'Open Instant Lead CRM',
                    'action_url' => $mailer->url('/social/leads'),
                ], [], $account->id);
            }
        } catch (\Throwable $e) {
            Log::warning('Meta lead email could not be queued.', ['lead_id' => $lead->id, 'exception' => $e::class]);
        }
        $this->notifyTenant($account, $lead, $extracted);
        $this->welcomeLead($account, $lead, $normalizedPhone, $extracted);

        return true;
    }

    /** @param array<string, mixed> $value */
    private function keepForRetry(Account $account, SocialAccount $page, string $leadgenId, array $value, ?\App\Models\PendingLeadgen $pending): void
    {
        try {
            $pending ??= \App\Models\PendingLeadgen::query()->firstOrNew(['leadgen_id' => $leadgenId], [
                'account_id' => $account->id, 'social_account_id' => $page->id, 'payload' => $value,
            ]);
            $attempts = (int) $pending->attempts + 1;
            $pending->forceFill([
                'attempts' => $attempts,
                'last_error' => 'Meta did not return the lead (the Page connection may need reconnecting).',
                // 10 min, 20 min, 40 min ... at most every 6 hours.
                'next_attempt_at' => now()->addMinutes(min(360, 10 * (2 ** min(6, $attempts - 1)))),
            ])->save();

            app(\App\Services\Notifications\AccountAlerts::class)->notify(
                $account,
                'leadgen-fetch-'.$page->id,
                'A lead could not be read from Facebook',
                'A new lead from your Facebook / Instagram lead form arrived, but its details could not be fetched. It is kept and retried automatically. If your Page connection expired, reconnect it in Social Accounts.',
                'social',
                '/social/accounts',
                'Open Social Accounts',
            );
        } catch (Throwable $e) {
            Log::error('MetaLeadWebhookHandler: could not keep a lead for retry.', ['leadgen_id' => $leadgenId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @return array<int, array{name: string, values: list<string>}>|null
     */
    private function fetchLeadFieldData(string $leadgenId, SocialAccount $socialAccount): ?array
    {
        $pageAccessToken = $socialAccount->access_token;

        if (! $pageAccessToken) {
            Log::warning("MetaLeadWebhookHandler: leadgen {$leadgenId} — no Page Access Token stored for this SocialAccount.");

            return null;
        }

        // Phase 9 Task 2.1 — the Page connection that owns this webhook entry
        // (resolved from the signed payload's page_id, never from input) is
        // not asked again once it is known to be expired/revoked. This runs
        // inside Meta's webhook request, which must still answer 200 (a
        // non-2xx would make Meta redeliver forever), so the refusal is
        // logged with its safe code rather than returned as a 409.
        $connections = app(SocialConnectionService::class);

        try {
            $connections->assertUsable($socialAccount, 'leads.fetch');
        } catch (SocialConnectionException $e) {
            Log::warning("MetaLeadWebhookHandler: leadgen {$leadgenId} not fetched — the Page connection needs reconnecting.", [
                'social_account_id' => $socialAccount->id,
                'error_code' => $e->errorCode(),
            ]);

            return null;
        }

        try {
            $response = Http::withToken($pageAccessToken)->timeout(15)->get(
                'https://graph.facebook.com/'.self::API_VERSION."/{$leadgenId}",
                ['fields' => 'field_data']
            );
        } catch (Throwable $e) {
            Log::warning("MetaLeadWebhookHandler: could not reach Meta to fetch leadgen {$leadgenId}.", [
                'exception' => $e->getMessage(),
            ]);

            return null;
        }

        if ($response->failed()) {
            // Phase 9 Task 2.1 — an expired/revoked Page token is persisted on
            // the connection (the provider driver classifies the error); any
            // other rejection (rate limit, 5xx, validation) changes nothing.
            $result = $connections->observe($socialAccount, ProviderRequestFailed::fromResponse($response, 'Meta rejected the leadgen fetch.'), 'leads.fetch');

            if ($result) {
                Log::warning("MetaLeadWebhookHandler: leadgen {$leadgenId} not fetched — the Page connection is {$result->status}.", [
                    'social_account_id' => $socialAccount->id,
                    'error_code' => SocialConnectionException::for($socialAccount, $result->status)->errorCode(),
                ]);

                return null;
            }

            Log::warning("MetaLeadWebhookHandler: Meta rejected the leadgen {$leadgenId} fetch.", [
                'error' => $response->json('error.message'),
            ]);

            return null;
        }

        return $response->json('field_data', []);
    }

    /**
     * @param array<int, array{name: string, values: list<string>}> $fieldData
     * @return array{name: ?string, phone: ?string, email: ?string}
     */
    private function extractFields(array $fieldData): array
    {
        $result = ['name' => null, 'phone' => null, 'email' => null];

        foreach ($fieldData as $field) {
            $key = strtolower((string) ($field['name'] ?? ''));
            $value = $field['values'][0] ?? null;

            if ($value === null) {
                continue;
            }

            if ($result['phone'] === null && str_contains($key, 'phone')) {
                $result['phone'] = $value;
            } elseif ($result['email'] === null && str_contains($key, 'email')) {
                $result['email'] = $value;
            } elseif ($result['name'] === null && str_contains($key, 'name')) {
                $result['name'] = $value;
            }
        }

        return $result;
    }

    /**
     * @param array{name: ?string, phone: ?string, email: ?string} $extracted
     */
    private function notifyTenant(Account $account, Lead $lead, array $extracted): void
    {
        $notificationNumber = CrmLeadSetting::for($account->id)->meta_alert_phone ?: $account->primary_phone;

        if (! $notificationNumber) {
            $lead->forceFill(['tenant_notify_error' => 'No notification number configured for this account.'])->save();

            return;
        }

        $normalized = PhoneNumberNormalizer::normalize($notificationNumber);
        if ($normalized !== '' && $normalized === PhoneNumberNormalizer::normalize((string) $lead->lead_phone)) {
            $lead->forceFill(['tenant_notify_error' => 'The alert recipient matches the customer. Choose a different client number.'])->save();
            return;
        }

        if ($normalized === '') {
            $lead->forceFill(['tenant_notify_error' => "Configured notification number '{$notificationNumber}' is not valid."])->save();

            return;
        }

        $message = sprintf(
            "New lead from your Meta Ads campaign!\nName: %s\nPhone: %s\nEmail: %s",
            $extracted['name'] ?? 'N/A',
            $extracted['phone'] ?? 'N/A',
            $extracted['email'] ?? 'N/A',
        );

        $result = $this->send($account, $normalized, $message);

        if (! empty($result['success'])) {
            $lead->forceFill(['tenant_notified_at' => now(), 'tenant_notify_error' => null])->save();
        } else {
            $lead->forceFill(['tenant_notify_error' => $result['error'] ?? 'Send failed.'])->save();
        }
    }

    /**
     * @param array{name: ?string, phone: ?string, email: ?string} $extracted
     */
    private function welcomeLead(Account $account, Lead $lead, string $normalizedLeadPhone, array $extracted): void
    {
        if ($normalizedLeadPhone === '') {
            $lead->forceFill(['lead_welcome_error' => 'Lead submitted no usable phone number.'])->save();

            return;
        }

        $message = sprintf(
            "Hi %s, thanks for your interest! We've received your details and someone from our team will reach out shortly.",
            $extracted['name'] ?? 'there',
        );

        $result = $this->send($account, $normalizedLeadPhone, $message);

        if (! empty($result['success'])) {
            $lead->forceFill(['lead_welcomed_at' => now(), 'lead_welcome_error' => null])->save();
        } else {
            $lead->forceFill(['lead_welcome_error' => $result['error'] ?? 'Send failed.'])->save();
        }
    }

    /** Claim one failed notification before touching the provider. A lost response stays unconfirmed. */
    public function retryNotice(Account $account, int $id, string $target): void
    {
        $owner = $target === 'owner';
        $error = $owner ? 'tenant_notify_error' : 'lead_welcome_error';
        $sent = $owner ? 'tenant_notified_at' : 'lead_welcomed_at';
        $claim = 'Send unconfirmed. Check WhatsApp before contacting this recipient.';
        $lead = \Illuminate\Support\Facades\DB::transaction(function () use ($account, $id, $error, $sent, $claim) {
            $lead = Lead::forAccount($account->id)->where('provider', 'meta')->lockForUpdate()->findOrFail($id);
            abort_if($lead->$sent || !$lead->$error || $lead->$error === $claim, 409, 'Only a failed message can be retried. Refresh this lead.');
            $lead->forceFill([$error => $claim])->save();
            return $lead;
        });
        $fields = ['name' => $lead->lead_name, 'phone' => $lead->lead_phone, 'email' => $lead->lead_email];
        if ($owner) {
            $this->notifyTenant($account, $lead, $fields);
        } else {
            $this->welcomeLead($account, $lead, PhoneNumberNormalizer::normalize((string) $lead->lead_phone), $fields);
        }
    }

    /**
     * Phase 5 P5-A -- this used to resolve the engine driver and call
     * sendMessage() on it directly: no quota was consumed and no
     * dispatch-log row was written, so every Lead Ads notice/welcome was
     * a free, unaudited send. It now goes through the unified
     * individual-recipient path (the same one P5-2 moved the Social
     * Inbox lead reply onto), which owns the subscription/quota gate,
     * the disconnected-QR check, phone normalization, provider
     * resolution, the single quota consumption on a confirmed send and
     * the dispatch log on every terminal branch. No provider, quota or
     * logging logic lives here. $account is the tenant that owns the
     * connected Page (resolved in handleLeadgenChange()); nothing from
     * the webhook payload chooses the sending account.
     *
     * @return array{success: bool, error?: string}
     */
    private function send(Account $account, string $normalizedPhone, string $message): array
    {
        $result = DirectMessageDispatcher::dispatch(
            $account->id,
            $normalizedPhone,
            'text',
            ['body' => $message],
            source: self::DISPATCH_SOURCE,
        );

        if ($result['status'] === 'sent') {
            return ['success' => true];
        }

        return ['success' => false, 'error' => $result['message'] ?? 'Send failed.'];
    }
}
