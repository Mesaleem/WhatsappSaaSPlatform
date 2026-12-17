<?php

namespace App\Services\Ads;

use App\Support\MetaGraph;

use App\Models\Account;
use App\Models\AdCampaign;
use App\Models\SocialAccount;
use App\Models\WhatsAppSession;
use App\Services\Ads\Exceptions\AdCampaignConflict;
use App\Services\Ads\Exceptions\AdProviderOutcomeUnknown;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Services\SocialAuth\Exceptions\ProviderRequestFailed;
use App\Services\SocialAuth\SocialConnectionService;
use RuntimeException;
use Throwable;

/**
 * Social Media Marketing & Meta Ads Automation Expansion — Phase 3.
 * Meta Marketing API wrapper: launches a Campaign -> AdSet -> AdCreative
 * -> Ad chain for a tenant's connected Ad Account, and the pause/resume/
 * insights calls CheckAdPerformanceRules uses afterward.
 *
 * DISCLOSED — NOT INTEGRATION-TESTED: this environment has no live Meta
 * Business Manager / Ad Account / payment method to launch a real
 * campaign against, and launching one for real spends the tenant's ad
 * budget. Every request shape below follows Meta's PUBLISHED Marketing
 * API v27.0 contract (MetaGraph::VERSION) as accurately as documentation allows, but is
 * [Hypothesis] until verified against a live call — see the Phase 3
 * audit report for the specific mapping decisions this class makes and
 * why. Structural correctness (types, required fields per this app's own
 * data, error handling) is verified; Meta accepting the exact payload
 * shape at runtime is not.
 *
 * DISCLOSED SCOPE GAP: `ads_management` was not part of MetaOAuthProvider's
 * original SCOPES (Phase 1 deliberately deferred it to "the Ad Launcher,
 * a later phase" — see that class's docblock). This phase adds it. A
 * tenant who connected their Ad Account BEFORE this change has an
 * access_token that was never granted `ads_management` — Meta will
 * reject campaign-mutating calls for that token with an OAuthException
 * until the tenant reconnects (disconnect + Connect Meta Account again)
 * to re-consent under the new scope. This cannot be worked around
 * silently; it is a real re-auth requirement, flagged here and in the
 * audit report rather than assumed away.
 */
class MetaAdsService
{
    private const API_VERSION = MetaGraph::VERSION;

    /**
     * User-facing objective (this API's own vocabulary, see AdCampaign::
     * OBJECTIVES) -> Meta's ODAX campaign `objective`. Meta stopped
     * accepting legacy per-goal objectives (LEAD_GENERATION, MESSAGES,
     * LINK_CLICKS, ...) as top-level campaign objectives for most ad
     * accounts from 2022 onward, replacing them with six outcome-based
     * OUTCOME_* values; the specific goal now lives one level down, on
     * the AdSet's `optimization_goal` (see OPTIMIZATION_GOAL_MAP).
     * [Hypothesis] — documented Meta behavior, not verified live.
     */
    private const OBJECTIVE_MAP = [
        'LEAD_GENERATION' => 'OUTCOME_LEADS',
        'MESSAGES' => 'OUTCOME_ENGAGEMENT',
        'TRAFFIC' => 'OUTCOME_TRAFFIC',
        // Step 4 (Click-to-WhatsApp Ads). Pre-ODAX, Click-to-WhatsApp used
        // the same legacy 'MESSAGES' objective as Click-to-Messenger, only
        // the AdSet's destination_type differed (WHATSAPP vs MESSENGER) —
        // [Hypothesis], documented Meta precedent. Mapped to the SAME
        // OUTCOME_ENGAGEMENT ODAX objective as MESSAGES for that reason.
        'CLICK_TO_WHATSAPP' => 'OUTCOME_ENGAGEMENT',
        // 2026-12-02 — website sales (conversions tracked by the Meta pixel) and brand awareness.
        'SALES' => 'OUTCOME_SALES',
        'AWARENESS' => 'OUTCOME_AWARENESS',
        'ENGAGEMENT' => 'OUTCOME_ENGAGEMENT',
        'VIDEO_VIEWS' => 'OUTCOME_ENGAGEMENT',
        'APP_PROMOTION' => 'OUTCOME_APP_PROMOTION',
    ];

    /**
     * 2026-12-02 — the pixel events a SALES ad can optimise for (promoted_object.custom_event_type).
     * [Fact] documented Marketing API values.
     */
    public const CONVERSION_EVENTS = ['PURCHASE', 'ADD_TO_CART', 'INITIATE_CHECKOUT', 'ADD_PAYMENT_INFO', 'LEAD', 'COMPLETE_REGISTRATION', 'CONTENT_VIEW', 'CONTACT', 'SUBSCRIBE', 'SEARCH'];

    /** 2026-12-02 — detailed targeting categories and the Meta search type behind each. */
    public const TARGETING_SEARCH_TYPES = [
        'interests' => 'adinterest',
        'work_positions' => 'adworkposition',
        'work_employers' => 'adworkemployer',
    ];

    /** Objectives whose ad sends people to the advertiser's website (creative.link_url). */
    public const WEBSITE_OBJECTIVES = ['TRAFFIC', 'SALES'];

    /** AdSet-level optimization_goal per objective. [Hypothesis], see class docblock. */
    private const OPTIMIZATION_GOAL_MAP = [
        'LEAD_GENERATION' => 'LEAD_GENERATION',
        'MESSAGES' => 'CONVERSATIONS',
        'TRAFFIC' => 'LINK_CLICKS',
        // Step 4: a WhatsApp chat opened from an ad is the same
        // "CONVERSATIONS" optimization concept Meta already uses for
        // Messenger — [Hypothesis], see OBJECTIVE_MAP's note above.
        'CLICK_TO_WHATSAPP' => 'CONVERSATIONS',
        'SALES' => 'OFFSITE_CONVERSIONS',
        'AWARENESS' => 'REACH',
        'ENGAGEMENT' => 'POST_ENGAGEMENT',
        'VIDEO_VIEWS' => 'THRUPLAY',
        'APP_PROMOTION' => 'APP_INSTALLS',
    ];

    private const BILLING_EVENT = 'IMPRESSIONS';

    /**
     * Owner request (2026-09-30) — manual placements. Key => [publisher
     * platform, position] per Meta's AdSet targeting fields
     * publisher_platforms / facebook_positions / instagram_positions.
     * [Fact] documented position values: feed, story, facebook_reels
     * (Facebook) and stream, story, reels (Instagram). No placements =
     * Advantage+ (automatic) placements, which already include them all.
     */
    public const PLACEMENTS = [
        'facebook_feed' => ['facebook', 'feed'],
        'facebook_stories' => ['facebook', 'story'],
        'facebook_reels' => ['facebook', 'facebook_reels'],
        'instagram_feed' => ['instagram', 'stream'],
        'instagram_stories' => ['instagram', 'story'],
        'instagram_reels' => ['instagram', 'reels'],
        // 2026-10-15 — WhatsApp Status (Meta Placement targeting: whatsapp_positions = status).
        // Meta allows it only on Click-to-WhatsApp ads and never on its own: Instagram Stories
        // is added with it (placementsFor()).
        'whatsapp_status' => ['whatsapp', 'status'],
        // 2026-12-02 (owner: "where should the ad show — like Facebook"): the rest of Meta's
        // manual placements. [Fact] documented position values per platform.
        'facebook_marketplace' => ['facebook', 'marketplace'],
        // Meta retired Facebook Video feeds (v24+); its replacement is Reels, so an old choice still delivers.
        'facebook_video_feeds' => ['facebook', 'facebook_reels'],
        'facebook_right_column' => ['facebook', 'right_hand_column'],
        'facebook_search' => ['facebook', 'search'],
        'facebook_instream_video' => ['facebook', 'instream_video'],
        'instagram_explore' => ['instagram', 'explore'],
        'instagram_profile_feed' => ['instagram', 'profile_feed'],
        // Meta removed Messenger Stories in every API version (Oct 2026): still accepted from old drafts, never sent.
        'messenger_stories' => null,
        'audience_network' => ['audience_network', 'classic'],
    ];

    /**
     * The placements actually sent: WhatsApp Status always travels with Instagram Stories.
     *
     * @param  list<string>  $placements
     * @return list<string>
     */
    public static function placementsFor(array $placements): array
    {
        if (in_array('whatsapp_status', $placements, true) && ! in_array('instagram_stories', $placements, true)) {
            $placements[] = 'instagram_stories';
        }

        return array_values($placements);
    }

    // 2026-12-02 (owner: area names while typing): pincodes (zip), localities (neighborhood) and city areas (subcity) too.
    public const LOCATION_TYPES = ['country', 'region', 'city', 'zip', 'neighborhood', 'subcity'];

    /** Meta targeting `genders`: 1 = men, 2 = women; "all" sends no genders field. */
    public const GENDERS = ['all', 'male', 'female'];

    private const GENDER_CODES = ['male' => [1], 'female' => [2]];

    /**
     * Owner request (2026-09-30) — the ad's button (Meta call_to_action.type)
     * is chosen per campaign instead of being fixed per objective. First entry
     * = the default (the previous fixed value). [Hypothesis] per-objective
     * compatibility follows Meta's documented CTA lists; Meta stays the final
     * validator. Click-to-WhatsApp requires WHATSAPP_MESSAGE.
     */
    public const CALL_TO_ACTIONS = [
        'LEAD_GENERATION' => ['SIGN_UP', 'LEARN_MORE', 'APPLY_NOW', 'GET_QUOTE', 'SUBSCRIBE', 'DOWNLOAD', 'GET_OFFER', 'BOOK_TRAVEL', 'CONTACT_US'],
        'TRAFFIC' => ['LEARN_MORE', 'SHOP_NOW', 'SIGN_UP', 'APPLY_NOW', 'GET_QUOTE', 'BOOK_TRAVEL', 'CONTACT_US', 'DOWNLOAD', 'GET_OFFER', 'SUBSCRIBE'],
        'MESSAGES' => ['LEARN_MORE', 'MESSAGE_PAGE', 'SHOP_NOW'],
        'CLICK_TO_WHATSAPP' => ['WHATSAPP_MESSAGE'],
        // 2026-12-02
        'SALES' => ['SHOP_NOW', 'BUY_NOW', 'ORDER_NOW', 'GET_OFFER', 'LEARN_MORE', 'SIGN_UP', 'BOOK_TRAVEL', 'SUBSCRIBE'],
        'AWARENESS' => ['LEARN_MORE', 'CONTACT_US', 'SHOP_NOW', 'SIGN_UP', 'BOOK_TRAVEL'],
        'ENGAGEMENT' => ['LEARN_MORE', 'CONTACT_US'],
        'VIDEO_VIEWS' => ['LEARN_MORE', 'SHOP_NOW'],
        'APP_PROMOTION' => ['INSTALL_MOBILE_APP'],
    ];

    /**
     * Meta amounts (daily_budget, amount_spent, spend_cap, balance) are in
     * the ad account currency's smallest unit — 100 per unit for most
     * currencies (INR paise), 1 for these. [Fact] Meta "currency offset"
     * table (Marketing API currencies reference).
     */
    private const ZERO_DECIMAL_CURRENCIES = ['CLP', 'COP', 'CRC', 'HUF', 'ISK', 'IDR', 'JPY', 'KRW', 'PYG', 'TWD', 'VND'];

    /** Meta ad account_status values a campaign can run under (1 ACTIVE, 9 IN_GRACE_PERIOD). */
    private const RUNNABLE_ACCOUNT_STATUSES = [1, 9];

    private const ACCOUNT_STATUS_LABELS = [
        1 => 'active', 2 => 'disabled', 3 => 'unsettled (payment due)', 7 => 'pending risk review', 8 => 'pending settlement',
        9 => 'in grace period', 100 => 'pending closure', 101 => 'closed',
    ];

    /**
     * Launches Campaign -> AdSet -> AdCreative -> Ad on Meta for the given
     * tenant Account.
     *
     * Phase 10 Task 2 — lifecycle hardening (replaces the earlier "persist only
     * after all four calls succeed" rule, which lost every failed or lost
     * launch):
     *   1. Everything checkable locally (Ad Account, token, connection health,
     *      objective, Page, CTWA number) is checked BEFORE any Meta write, so a
     *      missing prerequisite can no longer orphan a campaign at Meta.
     *   2. A LAUNCHING row is recorded before the first Meta write; each Meta id
     *      is stored on it as soon as Meta returns it.
     *   3. Success -> ACTIVE. A Meta rejection -> FAILED (objects already
     *      created stay on the row for manual review). No response / 5xx ->
     *      UNCONFIRMED and AdProviderOutcomeUnknown — never resent.
     *   4. $requestKey (the caller's Idempotency-Key) is unique per tenant: a
     *      repeat returns the stored row ($replayed = true) without calling Meta.
     *
     * @param array{
     *   campaign_name: string,
     *   objective: string,
     *   daily_budget: float,
     *   cpl_threshold?: float|null,
     *   targeting_specs: array{countries: list<string>, age_min: int, age_max: int, interests?: list<string>},
     *   creative: array{image_url: string|null, headline: string, primary_text: string}
     * } $payload
     */
    public function launch(Account $account, array $payload, ?string $requestKey = null, ?bool &$replayed = null): AdCampaign
    {
        $replayed = false;

        if ($requestKey !== null && ($existing = $this->findLaunch($account, $requestKey))) {
            $replayed = true;

            return $existing;
        }

        // 2026-12-13 (owner): the client chooses the ad account and Page (it may have several connected).
        $adAccount = $this->resolveAdAccount($account, self::chosenId($payload['ad_account_id'] ?? null));
        $page = $this->resolvePage($account, self::chosenId($payload['facebook_page_id'] ?? null));
        $accessToken = $adAccount->access_token;

        if (! $accessToken) {
            throw new RuntimeException('The connected Meta Ad Account has no stored access token. Please reconnect it.');
        }

        // Phase 9 Task 2 — an Ad Account already known to be expired/revoked
        // is refused before any Meta call (SocialConnectionException → 409).
        $connections = app(SocialConnectionService::class);
        $connections->assertUsable($adAccount, 'ads.launch');

        if (in_array('whatsapp_status', $payload['placements'] ?? [], true) && $payload['objective'] !== 'CLICK_TO_WHATSAPP') {
            throw new RuntimeException('WhatsApp Status ads must use the Click-to-WhatsApp objective.');
        }
        // QA fixes (2026-10-14): a lead-generation ad must open an instant form (it was
        // launched without one), and video is not sent as an image any more.
        if ($payload['objective'] === 'LEAD_GENERATION' && empty($payload['creative']['lead_gen_form_id'])) {
            throw new RuntimeException('Choose an instant form for this Page or create one in the ad launcher.');
        }
        // 2026-12-02: video ads are supported (createAdCreative uploads them); a video sent as image_url is moved.
        if (! empty($payload['creative']['image_url']) && preg_match('/\.(mp4|mov|m4v|webm|avi)(\?.*)?$/i', (string) $payload['creative']['image_url'])) {
            $payload['creative']['video_url'] ??= $payload['creative']['image_url'];
            $payload['creative']['image_url'] = null;
        }
        // Lead ads keep their ON_AD destination but need an external creative link too.
        if (in_array($payload['creative']['format'] ?? '', AdCreativeOptions::EXPERIENCES, true)) {
            $payload['creative']['link_url'] = 'https://fb.com/canvas_doc/'.$payload['creative']['canvas_id'];
        }
        if (in_array($payload['objective'], [...self::WEBSITE_OBJECTIVES, 'LEAD_GENERATION', 'APP_PROMOTION'], true) && empty($payload['creative']['link_url'])) {
            throw new RuntimeException('Enter the advertiser’s website or landing page URL.');
        }
        if ($payload['objective'] === 'SALES' && (empty($payload['pixel_id']) || empty($payload['conversion_event']))) {
            throw new RuntimeException('A sales ad needs the Meta pixel on your website and the event to count (e.g. Purchase).');
        }
        $whatsAppNumber = $this->preflight($account, $payload['objective'], $page, $payload['creative']['call_to_action'] ?? null);
        $this->assertTypedInterestsNarrow($accessToken, $payload['targeting_specs'] ?? []);

        // Owner request (2026-09-30): budget in the ad account's own currency,
        // and refuse up front when the ad account cannot run the budget. A
        // read-only probe; when Meta cannot be asked, the launch proceeds as
        // before (offset 100) and Meta remains the final judge.
        $info = $this->probeAdAccount($adAccount, $accessToken);
        $lifetime = ($payload['budget_type'] ?? AdCampaign::BUDGET_DAILY) === AdCampaign::BUDGET_LIFETIME;
        $this->assertBudgetFits($info, (float) ($lifetime ? $payload['lifetime_budget'] : $payload['daily_budget']), $lifetime ? 'total budget' : 'daily budget');
        $payload['_currency_offset'] = self::currencyOffset($info['currency'] ?? null);
        $payload['placements'] = self::placementsFor($payload['placements'] ?? []);
        $payload['_instagram_actor_id'] = $this->instagramActorFor($account, $payload['placements'], $page, self::chosenId($payload['instagram_account_id'] ?? null));

        $campaign = $this->recordLaunch($account, $adAccount, $payload + ['_currency' => $info['currency'] ?? null, '_page_id' => $page?->id], $requestKey);

        if ($campaign->wasRecentlyCreated === false) {
            $replayed = true;

            return $campaign;
        }

        try {
            return $this->launchWith($account, $campaign, $payload, $adAccount, $page, $accessToken, $whatsAppNumber);
        } catch (AdProviderOutcomeUnknown $e) {
            $this->settleLaunch($campaign, AdCampaign::STATUS_UNCONFIRMED, 'Meta did not confirm the launch (no response). It was not resent — check Meta Ads Manager.');
            Log::warning('MetaAdsService::launch() outcome unknown — not retried.', ['account_id' => $account->id, 'ad_campaign_id' => $campaign->id]);
            $e->campaign = $campaign;

            throw $e;
        } catch (ProviderRequestFailed $e) {
            // Meta rejected a call: if it means the Ad Account connection
            // itself is expired/revoked, that is persisted and reported as
            // SocialConnectionException; any other rejection is re-thrown as is.
            $this->settleLaunch($campaign, AdCampaign::STATUS_FAILED, self::safeProviderError('launch', $e));
            try {
                $connections->escalate($adAccount, $e, 'ads.launch');
            } catch (ProviderRequestFailed $rejected) {
                // 2026-12-13: say WHY Meta refused (its text written for end users), not only "Invalid parameter".
                $reason = self::metaUserMessage($rejected);
                throw new RuntimeException($reason !== null ? 'Meta refused the launch: '.$reason : $rejected->getMessage(), 0, $rejected);
            }
        } catch (Throwable $e) {
            $this->settleLaunch($campaign, AdCampaign::STATUS_FAILED, 'The launch stopped before Meta confirmed every step.');

            throw $e;
        }
    }

    /** The stored launch for this tenant's Idempotency-Key, if any. */
    public function findLaunch(Account $account, string $requestKey): ?AdCampaign
    {
        return AdCampaign::query()->forAccount($account->id)->where('launch_request_id', $requestKey)->first();
    }

    /**
     * Local prerequisites the Meta chain needs, checked before the first Meta
     * write (same messages as the in-chain checks they front-run).
     */
    private function preflight(Account $account, string $objective, ?SocialAccount $page, ?string $cta = null): ?string
    {
        if (! isset(self::OBJECTIVE_MAP[$objective])) {
            throw new RuntimeException("Unsupported objective '{$objective}'.");
        }

        if ($cta !== null && ! in_array($cta, self::CALL_TO_ACTIONS[$objective], true)) {
            throw new RuntimeException("The button '{$cta}' is not available for this objective.");
        }

        if (! $page) {
            throw new RuntimeException(in_array($objective, ['LEAD_GENERATION', 'MESSAGES', 'CLICK_TO_WHATSAPP'], true)
                ? "A connected Facebook Page is required to launch a {$objective} campaign. Connect one from the Social Hub first."
                : 'A connected Facebook Page is required to build ad creative. Connect one from the Social Hub first.');
        }

        return $objective === 'CLICK_TO_WHATSAPP' ? $this->resolveWhatsAppPhoneNumber($account) : null;
    }

    /** The LAUNCHING row, or the row a concurrent request with the same key already recorded. */
    private function recordLaunch(Account $account, SocialAccount $adAccount, array $payload, ?string $requestKey): AdCampaign
    {
        try {
            return AdCampaign::create([
                'account_id' => $account->id,
                'social_account_id' => $adAccount->id,
                'launch_request_id' => $requestKey,
                'name' => $payload['campaign_name'],
                'objective' => $payload['objective'],
                'status' => AdCampaign::STATUS_LAUNCHING,
                'daily_budget' => $payload['daily_budget'],
                'budget_type' => $payload['budget_type'] ?? AdCampaign::BUDGET_DAILY,
                'lifetime_budget' => $payload['lifetime_budget'] ?? null,
                'start_time' => $payload['start_time'] ?? null,
                'end_time' => $payload['end_time'] ?? null,
                // What the form sent, so the campaign can be duplicated / run again (no tokens, no Meta ids).
                'launch_spec' => [
                    'objective' => $payload['objective'],
                    'targeting_specs' => $payload['targeting_specs'],
                    'placements' => $payload['placements'] ?? [],
                    'creative' => $payload['creative'],
                    'cpl_threshold' => $payload['cpl_threshold'] ?? null,
                    'pixel_id' => $payload['pixel_id'] ?? null,
                    'conversion_event' => $payload['conversion_event'] ?? null,
                    'ad_account_id' => $adAccount->id,
                    'facebook_page_id' => $payload['_page_id'] ?? null,
                    'instagram_account_id' => $payload['instagram_account_id'] ?? null,
                ],
                'currency' => $payload['_currency'] ?? null,
                'cpl_threshold' => $payload['cpl_threshold'] ?? null,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            if ($requestKey !== null && ($existing = $this->findLaunch($account, $requestKey))) {
                return $existing;
            }

            throw $e;
        }
    }

    private function settleLaunch(AdCampaign $campaign, string $status, string $error): void
    {
        AdCampaign::query()->whereKey($campaign->id)->where('status', AdCampaign::STATUS_LAUNCHING)->update([
            'status' => $status,
            'last_provider_error' => mb_substr($error, 0, 255),
            'last_provider_error_at' => now(),
            'updated_at' => now(),
        ]);

        $campaign->refresh();
    }

    private function launchWith(Account $account, AdCampaign $campaign, array $payload, SocialAccount $adAccount, SocialAccount $page, string $accessToken, ?string $whatsAppNumber): AdCampaign
    {
        $objective = $payload['objective'];
        $metaObjective = self::OBJECTIVE_MAP[$objective];

        $metaCampaignId = $this->createCampaign($adAccount->provider_id, $accessToken, $payload['campaign_name'], $metaObjective);
        $campaign->forceFill(['meta_campaign_id' => $metaCampaignId])->save();

        try {
            $metaAdsetId = $this->createAdSet(
                $adAccount->provider_id,
                $accessToken,
                $metaCampaignId,
                $objective,
                $payload,
                $page,
                $whatsAppNumber
            );
            $campaign->forceFill(['meta_adset_id' => $metaAdsetId])->save();

            $flexible = ($payload['creative']['format'] ?? '') === 'flexible';
            $creativeId = $flexible ? null : $this->createAdCreative(
                $adAccount->provider_id,
                $accessToken,
                $page,
                $payload['creative'],
                $objective,
                $payload['_instagram_actor_id'] ?? null
            );

            $metaAdId = $this->createAd(
                $adAccount->provider_id,
                $accessToken,
                $metaAdsetId,
                $creativeId,
                $payload['campaign_name'],
                $flexible ? $payload['creative'] + ['call_to_action' => self::CALL_TO_ACTIONS[$objective][0]] : null,
                $page->provider_id,
                $payload['_instagram_actor_id'] ?? null
            );
        } catch (Throwable $e) {
            Log::error('MetaAdsService::launch() failed after campaign creation — orphaned Meta objects require manual review.', [
                'account_id' => $account->id,
                'ad_campaign_id' => $campaign->id,
                'meta_campaign_id' => $metaCampaignId,
                'exception' => $e->getMessage(),
            ]);

            throw $e;
        }

        AdCampaign::query()->whereKey($campaign->id)->where('status', AdCampaign::STATUS_LAUNCHING)->update([
            'meta_ad_id' => $metaAdId,
            'status' => AdCampaign::STATUS_ACTIVE,
            'updated_at' => now(),
        ]);

        return $campaign->refresh();
    }

    /** Kept for compatibility — both go through changeStatus()'s guarded transition. */
    public function pause(AdCampaign $campaign): void
    {
        $this->changeStatus($campaign, AdCampaign::STATUS_PAUSED);
    }

    public function resume(AdCampaign $campaign): void
    {
        $this->changeStatus($campaign, AdCampaign::STATUS_ACTIVE);
    }

    /**
     * Phase 10 Task 2 — the ONE place a campaign's Meta status is changed
     * (manual pause/resume and the auto-pause rule).
     *   - one change per campaign at a time (cache lock; a concurrent one → 409 AD_CAMPAIGN_BUSY);
     *   - already in the target state → no Meta call, returns false;
     *   - only ACTIVE → PAUSED and PAUSED → ACTIVE (anything else → 409 AD_CAMPAIGN_INVALID_STATE);
     *   - the local status changes only after Meta confirms, and only from the state it was read in;
     *   - Meta reports the campaign gone → UNAVAILABLE (409 AD_CAMPAIGN_UNAVAILABLE);
     *   - no response / 5xx → status unchanged, AdProviderOutcomeUnknown, never retried here.
     *
     * @return bool true when the status was changed, false when it already was $target
     */
    public function changeStatus(AdCampaign $campaign, string $target, ?string $autoPauseReason = null): bool
    {
        $from = match ($target) {
            AdCampaign::STATUS_PAUSED => AdCampaign::STATUS_ACTIVE,
            AdCampaign::STATUS_ACTIVE => AdCampaign::STATUS_PAUSED,
            default => throw new RuntimeException("Unsupported campaign status '{$target}'."),
        };

        $lock = Cache::lock("ad-campaign-status:{$campaign->id}", 60);

        if (! $lock->get()) {
            throw new AdCampaignConflict('Another change to this campaign is in progress. Try again in a moment.', 'AD_CAMPAIGN_BUSY', 409, $campaign);
        }

        try {
            $campaign->refresh();

            if ($campaign->status === $target) {
                return false;
            }

            if ($campaign->status !== $from || ! $campaign->meta_campaign_id) {
                throw new AdCampaignConflict(
                    $campaign->status === AdCampaign::STATUS_UNAVAILABLE
                        ? 'Meta reports this campaign no longer exists or cannot be loaded, so it cannot be changed here.'
                        : "A campaign in status {$campaign->status} cannot be ".($target === AdCampaign::STATUS_PAUSED ? 'paused' : 'resumed').'.',
                    $campaign->status === AdCampaign::STATUS_UNAVAILABLE ? 'AD_CAMPAIGN_UNAVAILABLE' : 'AD_CAMPAIGN_INVALID_STATE',
                    409,
                    $campaign,
                );
            }

            $this->setCampaignStatus($campaign, $target);

            $changes = ['status' => $target, 'last_provider_error' => null, 'last_provider_error_at' => null, 'updated_at' => now()];
            $changes += $target === AdCampaign::STATUS_ACTIVE
                ? ['auto_paused_at' => null, 'auto_pause_reason' => null, 'meta_stop_status' => null]
                : ($autoPauseReason !== null ? ['auto_paused_at' => now(), 'auto_pause_reason' => $autoPauseReason] : []);

            AdCampaign::query()->whereKey($campaign->id)->where('status', $from)->update($changes);
            $campaign->refresh();

            return true;
        } finally {
            $lock->release();
        }
    }

    // ================================================================ Phase B (2026-10-15)

    /**
     * Why a campaign cannot be resumed right now, in words a client can act on —
     * or null. Checked before the Meta status call: its end date passed, or the ad
     * account cannot spend (payment due / disabled / spend cap used up). When Meta
     * cannot be asked, null (Meta stays the final judge).
     */
    public function resumeBlocker(AdCampaign $campaign): ?string
    {
        if ($campaign->hasEnded()) {
            return sprintf('This campaign ended on %s IST. Extend its end date with "Edit budget", or use "Run again" to start a new one.', $campaign->end_time->copy()->timezone('Asia/Kolkata')->format('j M Y, g:i A'));
        }

        $adAccount = $campaign->socialAccount;
        if (! $adAccount?->access_token) {
            return null;
        }

        $info = $this->probeAdAccount($adAccount, $adAccount->access_token);
        if ($info === null) {
            return null;
        }

        if ($info['runnable'] === false) {
            return in_array($info['account_status'], [3, 8], true)
                ? 'Your Meta ad account has a payment due, so ads cannot run. Pay the due amount or update the payment method in Meta Billing & payments, then press Resume again.'
                : "Your Meta ad account is {$info['account_status_label']}, so ads cannot run. Resolve it in Meta Ads Manager, then press Resume again.";
        }

        if ($info['remaining_spend_cap'] !== null && $info['remaining_spend_cap'] <= 0) {
            return 'Your Meta ad account has used up its spending limit. Raise or remove the account spending limit in Meta Billing & payments, then press Resume again.';
        }

        return null;
    }

    /**
     * Phase B — change a running or paused campaign's budget (and, optionally, its
     * end date) on Meta, then locally. The budget type cannot change (Meta: an ad set
     * keeps daily or lifetime). Same per-campaign lock as status changes.
     */
    public function updateBudget(AdCampaign $campaign, float $amount, ?\DateTimeInterface $endTime = null): AdCampaign
    {
        $lock = Cache::lock("ad-campaign-status:{$campaign->id}", 60);

        if (! $lock->get()) {
            throw new AdCampaignConflict('Another change to this campaign is in progress. Try again in a moment.', 'AD_CAMPAIGN_BUSY', 409, $campaign);
        }

        try {
            $campaign->refresh();

            if (! in_array($campaign->status, [AdCampaign::STATUS_ACTIVE, AdCampaign::STATUS_PAUSED], true) || ! $campaign->meta_adset_id) {
                throw new AdCampaignConflict("A campaign in status {$campaign->status} cannot change its budget.", 'AD_CAMPAIGN_INVALID_STATE', 409, $campaign);
            }

            $accessToken = $campaign->socialAccount?->access_token ?: throw new RuntimeException('The connected Meta Ad Account has no stored access token. Please reconnect it.');
            $connections = app(SocialConnectionService::class);
            $connections->assertUsable($campaign->socialAccount, 'ads.budget');

            $lifetime = $campaign->isLifetimeBudget();
            $field = $lifetime ? 'lifetime_budget' : 'daily_budget';
            $body = [$field => (int) round($amount * self::currencyOffset($campaign->currency))];
            if ($endTime !== null) {
                $body['end_time'] = $endTime->format(DATE_ATOM);
            }

            try {
                $this->post($accessToken, "/{$campaign->meta_adset_id}", $body);
                // Paused here = paused on Meta: a finished campaign whose end date is moved
                // later must not start spending until Resume (the guard only watches ACTIVE ones).
                if ($campaign->status === AdCampaign::STATUS_PAUSED) {
                    $this->post($accessToken, "/{$campaign->meta_campaign_id}", ['status' => AdCampaign::STATUS_PAUSED]);
                }
            } catch (AdProviderOutcomeUnknown $e) {
                $this->noteProviderError($campaign, 'Meta did not confirm the budget change (no response). Check Meta Ads Manager before trying again.');

                throw $e;
            } catch (ProviderRequestFailed $e) {
                $this->noteProviderError($campaign, self::safeProviderError('budget change', $e));
                $connections->escalate($campaign->socialAccount, $e, 'ads.budget');
            }

            $extended = $endTime !== null && $endTime > now();
            $campaign->forceFill(
                [$field => $amount]
                + ($endTime !== null ? ['end_time' => $endTime] : [])
                // No longer "finished" once the end date is in the future; it waits for Resume.
                + ($extended && $campaign->meta_stop_status === 'COMPLETED' ? ['meta_stop_status' => null] : [])
                + ['last_provider_error' => null, 'last_provider_error_at' => null]
            )->save();

            return $campaign->refresh();
        } finally {
            $lock->release();
        }
    }

    // ================================================================ owner request 2026-09-30

    /**
     * The target's Meta ad account: name, currency, status and money figures
     * (amount spent, spend cap, balance) in MAJOR units of its own currency.
     * A read — nothing is changed at Meta.
     *
     * @return array<string, mixed>
     */
    public function adAccountInfo(Account $account, ?int $adAccountId = null): array
    {
        $adAccount = $this->resolveAdAccount($account, $adAccountId);
        $accessToken = $adAccount->access_token ?: throw new RuntimeException('The connected Meta Ad Account has no stored access token. Please reconnect it.');
        $connections = app(SocialConnectionService::class);
        $connections->assertUsable($adAccount, 'ads.account');

        try {
            $response = Http::withToken($accessToken)->timeout(15)->get(
                'https://graph.facebook.com/'.self::API_VERSION."/{$adAccount->provider_id}",
                ['fields' => 'name,currency,account_status,amount_spent,spend_cap,balance,is_prepay_account']
            );
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach Meta to read the ad account.', previous: $e);
        }

        if ($response->failed()) {
            $connections->escalate($adAccount, ProviderRequestFailed::fromResponse($response, 'Meta rejected the ad account request.'), 'ads.account');
        }

        $info = self::normalizeAccountInfo($response->json() ?? []);
        return $info + [
            'available_funds_display' => $info['is_prepay_account'] === true
                ? $this->prepaidDisplay($adAccount, $accessToken, $info['currency']) : null,
            'provider_id' => $adAccount->provider_id,
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Meta sometimes includes a formatted amount in the prepaid payment label.
     * It is presentation text, never a numeric input to the budget guard.
     * Read separately so missing billing permissions cannot break account status.
     */
    private function prepaidDisplay(SocialAccount $account, string $token, ?string $currency): ?string
    {
        if (!$currency || !preg_match('/^[A-Z]{3}$/D', $currency)) {
            return null;
        }
        try {
            $response = Http::withToken($token)->timeout(5)->get(
                'https://graph.facebook.com/'.self::API_VERSION."/{$account->provider_id}",
                ['fields' => 'funding_source_details']
            );
            if (!$response->successful() || $response->json('error')) {
                return null;
            }
            $label = $response->json('funding_source_details.display_string');
        } catch (Throwable) {
            return null;
        }
        if (!is_string($label) || strlen($label) > 180) {
            return null;
        }

        // Only return the amount from an explicit funds label. Reject card suffixes,
        // coupon descriptions and unexpected formats. Preserve Meta's decimal separators.
        $label = trim((string) preg_replace('/[\p{Z}\s]+/u', ' ', $label));
        if (!preg_match('/^(?:available (?:funds|balance)|prepaid (?:funds|balance)|उपलब्ध (?:फ़ंड|फंड|राशि|बैलेंस))\s*[:\-]?\s*(?:\(([^()]+)\)|([^()]+))$/iuD', $label, $match)) {
            return null;
        }
        $amount = trim($match[2] ?? $match[1]);
        $symbol = ['INR' => '₹', 'USD' => '$', 'EUR' => '€', 'GBP' => '£', 'JPY' => '¥'][$currency] ?? '';
        $unit = $currency.($symbol !== '' ? '|'.preg_quote($symbol, '/') : '');
        $number = '[0-9]+(?:[., ][0-9]+)*';
        $pattern = "/^(?:(?:{$unit}) ?{$number}(?: ?{$currency})?|{$number} ?(?:{$unit}))$/iuD";
        return preg_match($pattern, $amount) ? $amount : null;
    }

    /**
     * Meta location search (Targeting Search API, type=adgeolocation) for the
     * launch form — countries, regions (states) and cities, each with the key
     * Meta targets by. A read.
     *
     * @return list<array{key: string, name: string, type: string, country_code: ?string, country_name: ?string, region: ?string}>
     */
    public function searchLocations(Account $account, string $query, int $limit = 10): array
    {
        // 2026-12-02 (owner: area names while typing): any Meta token can search locations, so the client's
        // Ad Account is not needed — see searchToken().
        [$accessToken, $source] = $this->searchToken($account, 'ads.locations');
        $connections = app(SocialConnectionService::class);

        try {
            $response = Http::withToken($accessToken)->timeout(10)->get('https://graph.facebook.com/'.self::API_VERSION.'/search', [
                'type' => 'adgeolocation',
                'q' => $query,
                'location_types' => json_encode(self::LOCATION_TYPES),
                'limit' => $limit,
            ]);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach Meta to search locations.', previous: $e);
        }

        if ($response->failed()) {
            $failure = ProviderRequestFailed::fromResponse($response, 'Meta rejected the location search.');
            $source ? $connections->escalate($source, $failure, 'ads.locations') : throw new RuntimeException('Meta rejected the location search. Try again, or connect your Meta account in Social Accounts.');
        }

        return collect($response->json('data') ?? [])
            ->filter(fn ($row) => is_array($row) && isset($row['key'], $row['name'], $row['type']) && in_array($row['type'], self::LOCATION_TYPES, true))
            ->map(fn (array $row) => [
                'key' => (string) $row['key'],
                'name' => (string) $row['name'],
                'type' => (string) $row['type'],
                'country_code' => isset($row['country_code']) ? (string) $row['country_code'] : null,
                'country_name' => isset($row['country_name']) ? (string) $row['country_name'] : null,
                'region' => isset($row['region']) ? (string) $row['region'] : null,
            ])
            ->values()->all();
    }

    /** Best-effort read used by launch(); null when Meta cannot be asked (the launch then proceeds as before). */
    private function probeAdAccount(SocialAccount $adAccount, string $accessToken): ?array
    {
        try {
            $response = Http::withToken($accessToken)->timeout(10)->get(
                'https://graph.facebook.com/'.self::API_VERSION."/{$adAccount->provider_id}",
                ['fields' => 'name,currency,account_status,amount_spent,spend_cap,balance']
            );
        } catch (Throwable $e) {
            Log::warning('MetaAdsService: ad account probe unreachable before launch.', ['social_account_id' => $adAccount->id]);

            return null;
        }

        if ($response->failed() || ! is_array($response->json()) || ! isset($response->json()['currency'])) {
            return null;
        }

        return self::normalizeAccountInfo($response->json());
    }

    private function assertBudgetFits(?array $info, float $budget, string $label = 'daily budget'): void
    {
        if ($info === null) {
            return;
        }

        if ($info['runnable'] === false) {
            throw new RuntimeException("The connected Meta ad account is {$info['account_status_label']}, so campaigns cannot run. Resolve it in Meta Ads Manager first.");
        }

        if ($info['remaining_spend_cap'] === null && $info['spend_cap'] !== null && $budget > $info['spend_cap']) {
            throw new RuntimeException('The budget exceeds the full Meta account spending limit. Check the limit in Meta Billing.');
        }
        if ($info['remaining_spend_cap'] !== null && $budget > $info['remaining_spend_cap']) {
            throw new RuntimeException(sprintf(
                'The %s (%s %s) is more than the %s %s left before the ad account reaches its spend cap. Lower the budget or raise the spend cap in Meta Ads Manager.',
                $label, $info['currency'], number_format($budget, 2), $info['currency'], number_format($info['remaining_spend_cap'], 2),
            ));
        }
    }

    /** @param array<string, mixed> $raw */
    private static function normalizeAccountInfo(array $raw): array
    {
        $currency = isset($raw['currency']) ? strtoupper((string) $raw['currency']) : null;
        $offset = self::currencyOffset($currency);
        $money = fn (string $key) => isset($raw[$key]) && is_numeric($raw[$key]) ? round(((float) $raw[$key]) / $offset, 2) : null;
        $status = isset($raw['account_status']) && is_numeric($raw['account_status']) ? (int) $raw['account_status'] : null;
        $spendCap = $money('spend_cap');
        $uncapped = $spendCap === 0.0;
        $spendCap = $spendCap !== null && $spendCap > 0 ? $spendCap : null; // 0 = no cap
        $spent = $money('amount_spent');

        return [
            'name' => isset($raw['name']) ? (string) $raw['name'] : null,
            'currency' => $currency,
            'account_status' => $status,
            'account_status_label' => $status !== null ? (self::ACCOUNT_STATUS_LABELS[$status] ?? "status {$status}") : null,
            'runnable' => $status !== null ? in_array($status, self::RUNNABLE_ACCOUNT_STATUSES, true) : null,
            'amount_spent' => $spent,
            'spend_cap' => $spendCap,
            // Missing counters cannot establish the remaining spending limit. Neither
            // this limit nor balance (bill due) represents prepaid available funds.
            'uncapped' => $uncapped,
            'is_prepay_account' => is_bool($raw['is_prepay_account'] ?? null) ? $raw['is_prepay_account'] : null,
            'remaining_spend_cap' => $spendCap !== null && $spent !== null ? max(0.0, round($spendCap - $spent, 2)) : null,
            'balance' => $money('balance'),
        ];
    }

    public static function currencyOffset(?string $currency): int
    {
        return $currency !== null && in_array(strtoupper($currency), self::ZERO_DECIMAL_CURRENCIES, true) ? 1 : 100;
    }

    /** @param array<string, mixed> $targeting */
    private static function geoLocations(array $targeting): array
    {
        $countries = array_values(array_filter((array) ($targeting['countries'] ?? []), fn ($c) => is_string($c) && $c !== ''));
        $geo = [];

        foreach ((array) ($targeting['locations'] ?? []) as $location) {
            match ($location['type'] ?? null) {
                'country' => $countries[] = strtoupper((string) $location['key']),
                'region' => $geo['regions'][] = ['key' => (string) $location['key']],
                'city' => $geo['cities'][] = ['key' => (string) $location['key']]
                    + (isset($location['radius_km']) ? ['radius' => (int) $location['radius_km'], 'distance_unit' => 'kilometer'] : []),
                // 2026-12-02: an area with a km radius is sent as its address + radius (Meta takes a radius
                // only on cities and custom locations); without one, by its Meta key.
                'zip', 'neighborhood', 'subcity' => isset($location['radius_km']) && ! empty($location['name'])
                    ? $geo['custom_locations'][] = ['address_string' => (string) $location['name'], 'radius' => (int) $location['radius_km'], 'distance_unit' => 'kilometer']
                    : $geo[['zip' => 'zips', 'neighborhood' => 'neighborhoods', 'subcity' => 'subcities'][$location['type']]][] = ['key' => (string) $location['key']],
                default => null,
            };
        }

        foreach ((array) ($targeting['custom_locations'] ?? []) as $point) {
            // 2026-12-02: a typed address with a radius (Meta geocodes `address_string`), else a lat/long pin.
            $geo['custom_locations'][] = (! empty($point['address']) && ! isset($point['latitude'])
                ? ['address_string' => (string) $point['address']]
                : ['latitude' => round((float) $point['latitude'], 6), 'longitude' => round((float) $point['longitude'], 6)])
                + ['radius' => (int) $point['radius_km'], 'distance_unit' => 'kilometer'];
        }

        if ($countries !== []) {
            $geo['countries'] = array_values(array_unique($countries));
        }

        return $geo;
    }

    /**
     * The ad set's budget (Meta wants the ad account currency's smallest unit — paise for INR)
     * and schedule. A lifetime budget always carries end_time (validated before this).
     */
    private static function budgetAndSchedule(array $payload): array
    {
        $offset = $payload['_currency_offset'] ?? 100;
        $lifetime = ($payload['budget_type'] ?? AdCampaign::BUDGET_DAILY) === AdCampaign::BUDGET_LIFETIME;
        $time = fn ($value) => $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : (string) $value;

        return array_filter([
            $lifetime ? 'lifetime_budget' : 'daily_budget' => (int) round(((float) ($lifetime ? $payload['lifetime_budget'] : $payload['daily_budget'])) * $offset),
            'start_time' => isset($payload['start_time']) ? $time($payload['start_time']) : null,
            'end_time' => isset($payload['end_time']) ? $time($payload['end_time']) : null,
        ], fn ($value) => $value !== null);
    }

    /**
     * The Meta targeting spec for an ad set — also what reachEstimate() asks Meta about.
     *
     * @param array<string, mixed> $targeting validated targeting_specs
     * @param list<string> $placements
     */
    private function buildTargeting(string $accessToken, array $targeting, array $placements): array
    {
        return [
            // Countries, regions / cities from searchLocations() (Meta keys, a city optionally
            // with a radius) and pinned points with a radius, see geoLocations().
            'geo_locations' => self::geoLocations($targeting),
            ...self::placementTargeting($placements),
            'age_min' => $targeting['age_min'],
            'age_max' => $targeting['age_max'],
            ...(isset(self::GENDER_CODES[$targeting['gender'] ?? 'all']) ? ['genders' => self::GENDER_CODES[$targeting['gender']]] : []),
            ...$this->buildDetailedTargeting($accessToken, $targeting),
            // Marketing API v23+ turns Advantage+ audience on by default, which makes the age and gender
            // above mere suggestions. Say explicitly that the chosen audience is the audience.
            'targeting_automation' => ['advantage_audience' => 0],
        ];
    }

    /**
     * 2026-12-02 — detailed targeting like Facebook's: interests, job titles and employers picked from Meta's
     * own search (exact ids), plus any free-text interests (resolved to their first match, as before). One
     * flexible_spec group, so a person matching ANY of them is in the audience (Facebook's default).
     *
     * @param  array<string, mixed>  $targeting
     */
    private function buildDetailedTargeting(string $accessToken, array $targeting): array
    {
        $group = [];
        $free = $this->buildInterestTargeting($accessToken, $targeting['interests'] ?? []);
        if ($free !== []) {
            $group['interests'] = $free['flexible_spec'][0]['interests'];
        }
        foreach (array_keys(self::TARGETING_SEARCH_TYPES) as $category) {
            foreach ((array) ($targeting['detailed'][$category] ?? []) as $item) {
                $group[$category][] = ['id' => (string) $item['id'], 'name' => (string) ($item['name'] ?? '')];
            }
        }
        foreach ($group as $category => $items) {
            $group[$category] = array_values(collect($items)->unique('id')->all());
        }

        return $group === [] ? [] : ['flexible_spec' => [$group]];
    }

    /**
     * 2026-12-02 — Meta's targeting search for the detailed-targeting picker (interests, job titles,
     * employers). A read; each row carries Meta's id, so the ad targets exactly what was picked.
     *
     * @return list<array{id: string, name: string, audience_lower: int|null, audience_upper: int|null, path: string|null}>
     */
    public function searchTargeting(Account $account, string $category, string $query, int $limit = 15): array
    {
        $type = self::TARGETING_SEARCH_TYPES[$category] ?? throw new RuntimeException("Unknown targeting category '{$category}'.");
        [$accessToken, $source] = $this->searchToken($account, 'ads.targeting_search');
        $connections = app(SocialConnectionService::class);

        try {
            $response = Http::withToken($accessToken)->timeout(10)->get('https://graph.facebook.com/'.self::API_VERSION.'/search', [
                'type' => $type,
                'q' => $query,
                'limit' => $limit,
            ]);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach Meta to search targeting.', previous: $e);
        }

        if ($response->failed()) {
            $failure = ProviderRequestFailed::fromResponse($response, 'Meta rejected the targeting search.');
            $source ? $connections->escalate($source, $failure, 'ads.targeting_search') : throw new RuntimeException('Meta rejected the targeting search. Try again, or connect your Meta account in Social Accounts.');
        }

        return collect($response->json('data') ?? [])
            ->filter(fn ($row) => is_array($row) && isset($row['id'], $row['name']))
            ->map(fn (array $row) => [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'audience_lower' => is_numeric($row['audience_size_lower_bound'] ?? $row['audience_size'] ?? null) ? (int) ($row['audience_size_lower_bound'] ?? $row['audience_size']) : null,
                'audience_upper' => is_numeric($row['audience_size_upper_bound'] ?? null) ? (int) $row['audience_size_upper_bound'] : null,
                'path' => isset($row['path']) && is_array($row['path']) ? implode(' > ', array_map('strval', $row['path'])) : null,
            ])
            ->values()->all();
    }

    /**
     * 2026-12-02 — the ad account's Meta pixels (datasets), for a SALES ad's conversion tracking. A read.
     *
     * @return list<array{id: string, name: string, last_fired_time: string|null, is_unavailable: bool}>
     */
    public function pixels(Account $account, ?int $adAccountId = null): array
    {
        $adAccount = $this->resolveAdAccount($account, $adAccountId);
        $accessToken = $adAccount->access_token ?: throw new RuntimeException('The connected Meta Ad Account has no stored access token. Please reconnect it.');
        $connections = app(SocialConnectionService::class);
        $connections->assertUsable($adAccount, 'ads.pixels');

        try {
            $response = Http::withToken($accessToken)->timeout(10)->get(
                'https://graph.facebook.com/'.self::API_VERSION."/{$adAccount->provider_id}/adspixels",
                ['fields' => 'id,name,last_fired_time,is_unavailable', 'limit' => 50]
            );
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach Meta to list the pixels.', previous: $e);
        }

        if ($response->failed()) {
            $connections->escalate($adAccount, ProviderRequestFailed::fromResponse($response, 'Meta rejected the pixel list.'), 'ads.pixels');
        }

        return collect($response->json('data') ?? [])
            ->filter(fn ($row) => is_array($row) && isset($row['id']))
            ->map(fn (array $row) => [
                'id' => (string) $row['id'],
                'name' => (string) ($row['name'] ?? 'Pixel '.$row['id']),
                'last_fired_time' => isset($row['last_fired_time']) ? (string) $row['last_fired_time'] : null,
                'is_unavailable' => (bool) ($row['is_unavailable'] ?? false),
            ])
            ->values()->all();
    }

    /**
     * 2026-12-02 (owner: "per day money spent — how many leads will come"): Meta's delivery estimate for the
     * objective and daily budget — estimated people reached and results (leads, clicks, conversations,
     * purchases…) per day, read off Meta's daily outcomes curve at the budget. Null when Meta has no curve.
     *
     * @param  array<string, mixed>  $targeting
     * @param  list<string>  $placements
     * @return array{daily_reach: int, daily_results: int, result_label: string, daily_budget: float}|null
     */
    private function dailyEstimate(SocialAccount $adAccount, string $accessToken, Account $account, array $targeting, array $placements, string $objective, float $dailyBudget, array $tracking = [], ?int $pageId = null): ?array
    {
        $promoted = match ($objective) {
            'SALES' => ! empty($tracking['pixel_id']) ? ['pixel_id' => (string) $tracking['pixel_id'], 'custom_event_type' => (string) ($tracking['conversion_event'] ?? 'PURCHASE')] : null,
            'LEAD_GENERATION', 'MESSAGES', 'CLICK_TO_WHATSAPP' => ($page = $this->resolvePage($account, $pageId)) ? ['page_id' => $page->provider_id] : null,
            default => null,
        };
        $info = $this->probeAdAccount($adAccount, $accessToken);
        $offset = self::currencyOffset($info['currency'] ?? null);

        try {
            $response = Http::withToken($accessToken)->timeout(15)->get(
                'https://graph.facebook.com/'.self::API_VERSION."/{$adAccount->provider_id}/delivery_estimate",
                array_filter([
                    'optimization_goal' => self::OPTIMIZATION_GOAL_MAP[$objective],
                    'targeting_spec' => json_encode($this->buildTargeting($accessToken, $targeting, self::placementsFor($placements))),
                    'promoted_object' => $promoted ? json_encode($promoted) : null,
                ])
            );
        } catch (Throwable) {
            return null;
        }
        if ($response->failed()) {
            return null;
        }

        $curve = collect($response->json('data.0.daily_outcomes_curve') ?? [])
            ->filter(fn ($p) => is_array($p) && is_numeric($p['spend'] ?? null))
            ->sortBy('spend')->values();
        if ($curve->isEmpty()) {
            return null;
        }

        $spend = $dailyBudget * $offset;
        $at = function (string $field) use ($curve, $spend): float {
            $prev = null;
            foreach ($curve as $point) {
                if ((float) $point['spend'] >= $spend) {
                    if ($prev === null || (float) $point['spend'] === (float) $prev['spend']) {
                        return (float) ($point[$field] ?? 0);
                    }
                    $t = ($spend - (float) $prev['spend']) / ((float) $point['spend'] - (float) $prev['spend']);

                    return (float) ($prev[$field] ?? 0) + $t * ((float) ($point[$field] ?? 0) - (float) ($prev[$field] ?? 0));
                }
                $prev = $point;
            }

            return (float) ($prev[$field] ?? 0); // beyond Meta's curve: its last (highest) point
        };

        return [
            'daily_reach' => (int) round($at('reach')),
            'daily_results' => (int) round($at('actions')),
            'result_label' => self::RESULT_LABELS[$objective],
            'daily_budget' => $dailyBudget,
        ];
    }

    /** What one "result" is for each objective (Meta's optimisation event). */
    public const RESULT_LABELS = [
        'LEAD_GENERATION' => 'leads',
        'MESSAGES' => 'conversations',
        'CLICK_TO_WHATSAPP' => 'WhatsApp chats',
        'TRAFFIC' => 'website visits (link clicks)',
        'SALES' => 'conversions',
        'AWARENESS' => 'people reached',
        'ENGAGEMENT' => 'post engagements',
        'VIDEO_VIEWS' => 'ThruPlays',
        'APP_PROMOTION' => 'app installs',
    ];

    /**
     * Meta's estimated audience size (GET act_{id}/reachestimate) for targeting
     * from the launch form. A read. Null when Meta gives no usable estimate
     * (it answers -1 for some audiences, or the call fails for a non-connection reason).
     *
     * @param array<string, mixed> $targeting validated targeting_specs
     * @param list<string> $placements
     * @return array{users_lower_bound: int, users_upper_bound: int}|null
     */
    public function reachEstimate(Account $account, array $targeting, array $placements = [], ?string $objective = null, ?float $dailyBudget = null, array $tracking = [], ?int $adAccountId = null, ?int $pageId = null): ?array
    {
        $adAccount = $this->resolveAdAccount($account, $adAccountId);
        $accessToken = $adAccount->access_token ?: throw new RuntimeException('The connected Meta Ad Account has no stored access token. Please reconnect it.');
        $connections = app(SocialConnectionService::class);
        $connections->assertUsable($adAccount, 'ads.reach_estimate');

        try {
            $response = Http::withToken($accessToken)->timeout(15)->get(
                'https://graph.facebook.com/'.self::API_VERSION."/{$adAccount->provider_id}/reachestimate",
                ['targeting_spec' => json_encode($this->buildTargeting($accessToken, $targeting, $placements))]
            );
        } catch (Throwable) {
            return null;
        }

        if ($response->failed()) {
            // An expired / revoked connection is persisted and thrown; anything else is "no estimate".
            if ($connections->observe($adAccount, ProviderRequestFailed::fromResponse($response, 'Meta rejected the reach estimate.'), 'ads.reach_estimate')) {
                $connections->assertUsable($adAccount, 'ads.reach_estimate');
            }

            return null;
        }

        $data = $response->json('data');
        $row = is_array($data) && array_is_list($data) ? ($data[0] ?? null) : $data;
        $lower = is_array($row) && is_numeric($row['users_lower_bound'] ?? null) ? (int) $row['users_lower_bound'] : -1;
        $upper = is_array($row) && is_numeric($row['users_upper_bound'] ?? null) ? (int) $row['users_upper_bound'] : -1;

        $audience = $lower >= 0 && $upper >= $lower ? ['users_lower_bound' => $lower, 'users_upper_bound' => $upper] : null;
        // 2026-12-02: with an objective and a daily budget, also the estimated daily reach and results.
        $wantsDaily = $objective !== null && $dailyBudget !== null && $dailyBudget > 0;
        $daily = $wantsDaily ? $this->dailyEstimate($adAccount, $accessToken, $account, $targeting, $placements, $objective, $dailyBudget, $tracking, $pageId) : null;

        if ($audience === null && $daily === null) {
            return null;
        }

        return ($audience ?? ['users_lower_bound' => null, 'users_upper_bound' => null]) + ($wantsDaily ? ['daily' => $daily] : []);
    }

    /** @param list<string> $placements */
    private static function placementTargeting(array $placements): array
    {
        if ($placements === []) {
            return [];
        }

        $targeting = [];
        foreach ($placements as $placement) {
            if (self::PLACEMENTS[$placement] === null) {
                continue;
            }
            [$platform, $position] = self::PLACEMENTS[$placement];
            $targeting['publisher_platforms'][] = $platform;
            $targeting["{$platform}_positions"][] = $position;
        }
        if ($targeting === []) {
            return [];
        }
        foreach ($targeting as $key => $values) {
            $targeting[$key] = array_values(array_unique($values));
        }

        return $targeting;
    }

    /**
     * The tenant's connected Instagram business account, when the ad may run on Instagram.
     * 2026-12-13: the one linked to the ad's Page (metadata.linked_page_id); an Instagram linked to
     * ANOTHER Page is never used (Meta refuses that pairing — the ad then runs on Instagram as the Page).
     * A connection saved before the link was recorded (no linked_page_id) is used as before.
     */
    private function instagramActorFor(Account $account, array $placements, ?SocialAccount $page = null, ?int $selected = null): ?string
    {
        $mayRunOnInstagram = $placements === [] || collect($placements)->contains(fn ($p) => str_starts_with((string) $p, 'instagram_'));
        if (! $mayRunOnInstagram) {
            return null;
        }

        $accounts = SocialAccount::query()->forAccount($account->id)->ofAssetType('instagram')->orderBy('id')->get();
        $linkedTo = fn (SocialAccount $ig) => is_array($ig->metadata) ? ($ig->metadata['linked_page_id'] ?? null) : null;

        if ($selected !== null) {
            $ig = $accounts->firstWhere('id', $selected);
            if (!$ig || !$page || (string) $linkedTo($ig) !== (string) $page->provider_id || $ig->connectionStatus() !== 'connected') {
                throw new RuntimeException('Choose a connected Instagram profile linked to this Facebook Page in Social Accounts.');
            }

            return $ig->provider_id;
        }
        if ($page !== null && ($linked = $accounts->first(fn ($ig) => (string) $linkedTo($ig) === (string) $page->provider_id))) {
            return $linked->provider_id;
        }

        return $accounts->first(fn ($ig) => $linkedTo($ig) === null)?->provider_id;
    }

    /**
     * `leads` = Meta Lead Ads form actions; `conversations` = Meta messaging conversations
     * started (the result of Click-to-WhatsApp / Messages campaigns) — Phase 10 Task 6.
     *
     * @return array{spend: float, impressions: int, leads: int, conversations: int, cpl: float|null}
     */
    public function fetchInsights(AdCampaign $campaign): array
    {
        $accessToken = $campaign->socialAccount?->access_token;

        if (! $accessToken) {
            throw new RuntimeException("AdCampaign #{$campaign->id} has no reachable Ad Account access token.");
        }

        // Phase 9 Task 2 — a dead connection is not polled every cycle.
        app(SocialConnectionService::class)->assertUsable($campaign->socialAccount, 'ads.insights');

        try {
            $response = Http::withToken($accessToken)->timeout(15)->get(
                'https://graph.facebook.com/'.self::API_VERSION."/{$campaign->meta_campaign_id}/insights",
                [
                    // 'actions' carries the breakdown of conversion events
                    // (leadgen, link_click, ...) this campaign generated —
                    // leads are extracted from it by action_type below,
                    // since Meta's Insights API has no first-class 'leads'
                    // field, only the generic 'actions' array.
                    // 2026-10-19: + clicks, for CTR / CPC (CPM comes from spend / impressions).
                    'fields' => 'spend,impressions,clicks,actions,date_start'.($campaign->objective === 'VIDEO_VIEWS' ? ',video_thruplay_watched_actions' : ''),
                    'date_preset' => 'today',
                ]
            );
        } catch (Throwable $e) {
            throw new RuntimeException("Could not reach Meta to fetch insights for campaign {$campaign->meta_campaign_id}.", previous: $e);
        }

        if ($response->failed()) {
            app(SocialConnectionService::class)->escalate(
                $campaign->socialAccount,
                ProviderRequestFailed::fromResponse($response, 'Meta rejected the insights request.'),
                'ads.insights',
            );
        }

        $row = $response->json('data.0');

        if (! $row) {
            // No spend yet today (e.g. a campaign that just launched) —
            // Meta's Insights API returns an empty data set rather than a
            // zeroed row in this case, not an error.
            return ['spend' => 0.0, 'impressions' => 0, 'clicks' => 0, 'leads' => 0, 'conversations' => 0, 'cpl' => null, 'metric_date' => null];
        }

        return self::dailyInsights($campaign, $row);
    }

    public static function dailyInsights(AdCampaign $campaign, array $row): array
    {
        $spend = (float) ($row['spend'] ?? 0);
        $impressions = (int) ($row['impressions'] ?? 0);

        $leads = MetaAdDelivery::reportedLeads($row['actions'] ?? []) ?? 0;
        $conversations = 0;
        foreach ($row['actions'] ?? [] as $action) {
            // [Hypothesis]: 'onsite_conversion.messaging_conversation_started_7d' is Meta's documented action_type
            // for a messaging conversation started from an ad; matched by substring so a renamed attribution
            // window suffix is still counted.
            if (str_contains((string) ($action['action_type'] ?? ''), 'messaging_conversation_started')) {
                $conversations += (int) ($action['value'] ?? 0);
            }

        }

        $cpl = $leads > 0 ? round($spend / $leads, 2) : null;

        $insights = ['spend' => $spend, 'impressions' => $impressions, 'clicks' => (int) ($row['clicks'] ?? 0), 'leads' => $leads, 'conversations' => $conversations, 'cpl' => $cpl];
        // App install aliases can represent the same conversions. Do not add them together
        // or let these non-lead events inflate CRM lead counts and attribution reports.
        $actions = array_column((array) ($row['actions'] ?? []), 'value', 'action_type');
        // Instant forms can also appear in the broader "lead" aggregate. Keep
        // the narrower reporting count separate from the live budget rule.
        if ($campaign->objective === 'LEAD_GENERATION') {
            $insights['form_leads'] = (int) ($actions['onsite_conversion.lead_grouped'] ?? $actions['leadgen_grouped'] ?? $leads);
        }
        $results = match ($campaign->objective) {
            'APP_PROMOTION' => max((int) ($actions['omni_app_install'] ?? 0), (int) ($actions['mobile_app_install'] ?? 0), (int) ($actions['app_install'] ?? 0)),
            'ENGAGEMENT' => (int) ($actions['post_engagement'] ?? 0),
            'VIDEO_VIEWS' => (int) ($row['video_thruplay_watched_actions'][0]['value'] ?? 0),
            default => null,
        };
        if ($results !== null) {
            $insights['objective_results'] = $results;
        }
        $insights['metric_date'] = $row['date_start'] ?? now()->toDateString();
        return $insights;
    }

    /**
     * The tenant's connected Meta Ad Account. `provider_id` was stored
     * by MetaOAuthProvider::fetchAssets() straight from Graph API's
     * /me/adaccounts `id` field, which Meta returns ALREADY prefixed
     * "act_<numeric>" — [Fact], verified by reading that method directly.
     * Every Marketing API call below therefore uses $adAccount->provider_id
     * as-is; prefixing it with "act_" again would double it and 400 every
     * call.
     */
    /**
     * The ad account a campaign uses: the one the client chose ($id = its social_accounts id, own account
     * only), else the first connected one (as before 2026-12-13).
     */
    private function resolveAdAccount(Account $account, ?int $id = null): SocialAccount
    {
        $adAccount = SocialAccount::query()
            ->forAccount($account->id)
            ->ofAssetType('meta_ad_account')
            ->when($id !== null, fn ($q) => $q->whereKey($id), fn ($q) => $q->orderBy('id'))
            ->first();

        if (! $adAccount) {
            throw new RuntimeException($id !== null
                ? 'The chosen ad account is not connected to this client any more. Choose another one.'
                : 'No Meta Ad Account is connected for this tenant. Connect one from the Social Hub first.');
        }

        return $adAccount;
    }

    /** A chosen asset id from the request (null = not chosen). */
    private static function chosenId(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * 2026-12-13 — the connected ad accounts and Facebook Pages the launch form offers (no tokens).
     *
     * @return array{ad_accounts: list<array<string, mixed>>, pages: list<array<string, mixed>>}
     */
    public function adAssets(Account $account): array
    {
        $rows = SocialAccount::query()->forAccount($account->id)
            ->whereIn('asset_type', ['meta_ad_account', 'facebook_page', 'instagram'])
            ->orderBy('id')->get();
        $present = fn (SocialAccount $s) => [
            'id' => $s->id,
            'name' => (string) ($s->name ?: $s->provider_id),
            'provider_id' => (string) $s->provider_id,
            'health_status' => $s->health_status,
        ];

        return [
            'ad_accounts' => $rows->where('asset_type', 'meta_ad_account')->map($present)->values()->all(),
            'pages' => $rows->where('asset_type', 'facebook_page')->map(fn ($page) => $present($page) + (isset($page->metadata['webhooks_subscribed'])
                ? ['webhooks_subscribed' => (bool) $page->metadata['webhooks_subscribed']] : []))->values()->all(),
            'instagram' => $rows->where('asset_type', 'instagram')->map(fn ($ig) => [
                'id' => $ig->id,
                'name' => (string) ($ig->name ?: $ig->provider_id),
                'linked_page_id' => isset($ig->metadata['linked_page_id']) ? (string) $ig->metadata['linked_page_id'] : null,
                'connected' => $ig->connectionStatus() === 'connected',
            ])->values()->all(),
            'whatsapp_configured' => (bool) WhatsAppSession::where('account_id', $account->id)->first()?->meta_phone_number_id,
        ];
    }

    /**
     * 2026-12-02 — a token for Meta's targeting searches (locations, interests, job titles). These are reads
     * that need any valid Meta token, not the Ad Account itself: the client's Ad Account, else its Page or
     * Instagram connection, else the platform's own Meta app (app_id|app_secret, Admin → Social settings).
     * A client connection known to be expired / revoked is skipped. Returns [token, the connection or null].
     *
     * @return array{0: string, 1: SocialAccount|null}
     */
    private function searchToken(Account $account, string $operation): array
    {
        $connections = SocialAccount::query()->forAccount($account->id)
            ->whereIn('asset_type', ['meta_ad_account', 'facebook_page', 'instagram'])
            ->whereNotNull('access_token')
            ->get()
            ->sortBy(fn (SocialAccount $s) => array_search($s->asset_type, ['meta_ad_account', 'facebook_page', 'instagram'], true));

        foreach ($connections as $connection) {
            try {
                app(SocialConnectionService::class)->assertUsable($connection, $operation);
            } catch (Throwable) {
                continue;
            }

            return [(string) $connection->access_token, $connection];
        }

        $app = \App\Models\SocialProviderConfig::findByProviderCached('meta');
        if ($app?->client_id && $app?->client_secret) {
            return [$app->client_id.'|'.$app->client_secret, null];
        }

        throw new RuntimeException('To search areas and interests, connect your Meta (Facebook) account in Social Accounts first. You can still use "Use my current location" with a radius.');
    }

    /** The tenant's connected Facebook Page, if any — used as promoted_object/creative page_id. */
    /** The Facebook Page an ad uses: the chosen one (own account only), else the first connected. */
    private function resolvePage(Account $account, ?int $id = null): ?SocialAccount
    {
        $page = SocialAccount::query()
            ->forAccount($account->id)
            ->ofAssetType('facebook_page')
            ->when($id !== null, fn ($q) => $q->whereKey($id), fn ($q) => $q->orderBy('id'))
            ->first();

        if ($page === null && $id !== null) {
            throw new RuntimeException('The chosen Facebook Page is not connected to this client any more. Choose another one.');
        }

        return $page;
    }

    /** A missing field or denied read is unknown, never evidence that setup failed. */
    public function pageSetup(SocialAccount $page): array
    {
        $checks = ['leadgen_tos_accepted' => null, 'has_whatsapp_business_number' => null];
        try {
            if ($page->connectionStatus() !== 'connected' || !$page->access_token) {
                return $checks;
            }
            $read = fn ($fields) => Http::withToken($page->access_token)->timeout(4)
                ->get(MetaGraph::BASE_URL.'/'.rawurlencode($page->provider_id), ['fields' => $fields]);
            $response = $read(implode(',', array_keys($checks)));
            if ($response->status() === 400 && (int) $response->json('error.code') !== 190) {
                $response = $read('leadgen_tos_accepted');
            }
            if ($response->successful()) {
                foreach (array_keys($checks) as $field) {
                    if (is_bool($response->json($field))) {
                        $checks[$field] = $response->json($field);
                    }
                }
            }
        } catch (\Throwable) {
            // A setup probe must not block the form or expose provider credentials.
        }

        return $checks;
    }

    /**
     * Step 4 (Click-to-WhatsApp Ads). The tenant's connected WhatsApp
     * Business Cloud API phone number (WhatsAppSession.meta_phone_number_id
     * — the same field the WhatsApp module itself uses to route inbound
     * Meta webhook traffic, see MetaWebhookController::handleInboundMessages()).
     * Deliberately reuses this existing column rather than inventing a
     * new one — it is already the canonical "this tenant's WhatsApp
     * Business number" value elsewhere in this codebase.
     */
    private function resolveWhatsAppPhoneNumber(Account $account): string
    {
        $session = WhatsAppSession::where('account_id', $account->id)->first();

        if (! $session || ! $session->meta_phone_number_id) {
            throw new RuntimeException(
                'No WhatsApp Business phone number is configured for this tenant. Configure one under WhatsApp > Meta Config first.'
            );
        }

        return $session->meta_phone_number_id;
    }

    private function createCampaign(string $adAccountId, string $accessToken, string $name, string $metaObjective): string
    {
        $response = $this->post($accessToken, "/{$adAccountId}/campaigns", [
            'name' => $name,
            'objective' => $metaObjective,
            'status' => 'ACTIVE',
            // Meta requires special_ad_categories on every campaign since
            // the 2022 special-ad-category rollout; NONE is correct for a
            // generic lead/traffic/engagement campaign with no housing,
            // employment, credit, social-issue, or political content.
            'special_ad_categories' => [],
            // The budget lives on the ad set (no campaign budget): Marketing API v24+ requires this flag then.
            'is_adset_budget_sharing_enabled' => false,
        ]);

        return $this->createdId($response);
    }

    /**
     * @param array<string, mixed> $payload The full launch() payload — targeting_specs read from it here.
     */
    private function createAdSet(
        string $adAccountId,
        string $accessToken,
        string $metaCampaignId,
        string $objective,
        array $payload,
        ?SocialAccount $page,
        ?string $whatsAppNumber = null
    ): string {
        $targeting = $payload['targeting_specs'];

        $body = [
            'name' => $payload['campaign_name'].' - Ad Set',
            'campaign_id' => $metaCampaignId,
            // Meta's daily_budget is an integer in the ad account's
            // SMALLEST currency unit (e.g. paise/cents) — [Hypothesis],
            // documented Meta behavior. This app stores/accepts whole
            // currency units (see the ad_campaigns migration docblock);
            // *100 is the disclosed conversion, correct for 2-decimal
            // currencies (INR/USD) but NOT for zero-decimal currencies
            // (e.g. JPY) — a disclosed gap, not handled here.
            ...self::budgetAndSchedule($payload),
            'billing_event' => self::BILLING_EVENT,
            'optimization_goal' => self::OPTIMIZATION_GOAL_MAP[$objective],
            'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP',
            'status' => 'ACTIVE',
            'targeting' => $this->buildTargeting($accessToken, $targeting, $payload['placements'] ?? []),
        ];

        // LEAD_GENERATION and MESSAGES both require a promoted_object
        // naming the Page the leads/conversations attach to.
        // [Hypothesis], documented Meta requirement.
        if (in_array($objective, ['LEAD_GENERATION', 'MESSAGES'], true)) {
            if (! $page) {
                throw new RuntimeException(
                    "A connected Facebook Page is required to launch a {$objective} campaign. Connect one from the Social Hub first."
                );
            }

            $body['promoted_object'] = $objective === 'LEAD_GENERATION'
                ? ['page_id' => $page->provider_id]
                : ['page_id' => $page->provider_id, 'object_store_url' => null];

            $body['destination_type'] = $objective === 'LEAD_GENERATION' ? 'ON_AD' : 'MESSENGER';
        }

        // Step 4 (Click-to-WhatsApp Ads). destination_type => WHATSAPP,
        // with the tenant's connected WhatsApp Business phone number as
        // the promoted object, per this step's explicit instruction.
        //
        // DISCLOSED [Hypothesis] — NOT independently verified against a
        // live Meta call: Meta's most commonly documented CTWA path
        // promotes a Facebook Page whose WhatsApp Business Account is
        // already linked in Business Manager (promoted_object =
        // {"page_id": ...} only, same shape as MESSAGES above), with the
        // actual destination number implied by that Page's own WhatsApp
        // link — NOT passed explicitly in the API call. This
        // implementation instead follows the literal instruction given
        // for this step ("Set the promoted object to the tenant's
        // connected WhatsApp Business phone number") and sends the
        // number explicitly via a 'whatsapp_phone_number' key alongside
        // page_id. If Meta's API rejects an explicit phone number field
        // on a live call, the fix is to drop it and rely on the Page's
        // own WhatsApp Business linkage instead — flagged here rather
        // than silently guessed as correct.
        if ($objective === 'CLICK_TO_WHATSAPP') {
            if (! $page) {
                throw new RuntimeException(
                    'A connected Facebook Page is required to launch a CLICK_TO_WHATSAPP campaign. Connect one from the Social Hub first.'
                );
            }

            // Phase 10 Task 2 — resolved in preflight(), before any Meta write.
            $whatsAppNumber ??= throw new RuntimeException(
                'No WhatsApp Business phone number is configured for this tenant. Configure one under WhatsApp > Meta Config first.'
            );

            $body['promoted_object'] = [
                'page_id' => $page->provider_id,
                'whatsapp_phone_number' => $whatsAppNumber,
            ];
            $body['destination_type'] = 'WHATSAPP';
        }

        // 2026-12-02 — a website ad (Traffic / Sales) sends people to the advertiser's site; a Sales ad
        // optimises for the chosen pixel event.
        if ($objective === 'APP_PROMOTION') {
            $store = $payload['creative']['link_url'];
            $body['destination_type'] = 'APP';
            $body['promoted_object'] = ['application_id' => $payload['creative']['application_id'], 'object_store_url' => $store];
            $body['targeting']['device_platforms'] = ['mobile'];
            $body['targeting']['user_os'] = [strtolower(parse_url($store, PHP_URL_HOST)) === 'apps.apple.com' ? 'iOS' : 'Android'];
        }
        if (in_array($objective, ['ENGAGEMENT', 'VIDEO_VIEWS'], true)) {
            $body['destination_type'] = $objective === 'VIDEO_VIEWS' ? 'ON_VIDEO' : 'ON_POST';
        }
        if (in_array($objective, self::WEBSITE_OBJECTIVES, true) && !in_array($payload['creative']['format'] ?? '', AdCreativeOptions::EXPERIENCES, true)) {
            $body['destination_type'] = 'WEBSITE';
        }
        if ($objective === 'SALES') {
            $body['promoted_object'] = [
                'pixel_id' => (string) $payload['pixel_id'],
                'custom_event_type' => (string) $payload['conversion_event'],
            ];
        }

        $response = $this->post($accessToken, "/{$adAccountId}/adsets", $body);

        return $this->createdId($response);
    }

    /**
     * @return array{flexible_spec?: list<array{interests: list<array{id: string, name: string}>}>}
     */
    private function buildInterestTargeting(string $accessToken, array $interestNames): array
    {
        if ($interestNames === []) {
            return [];
        }

        $resolved = [];

        foreach ($interestNames as $interestName) {
            $match = $this->searchInterest($accessToken, $interestName);

            if ($match) {
                $resolved[] = $match;
            }
        }

        if ($resolved === []) {
            return [];
        }

        return ['flexible_spec' => [['interests' => $resolved]]];
    }

    /**
     * Red-team 2026-12-05 (owner asked for "1BHK / 2BHK" as interests): a typed interest Meta has no interest for is
     * dropped (searchInterest). When the typed box is the ONLY detailed targeting and every word is dropped, the ad
     * would silently reach everyone in the locations. Refused before anything is created on Meta. A mix with interests
     * picked from the search, or at least one typed word that matches, launches as before.
     *
     * @param  array<string, mixed>  $targeting
     */
    private function assertTypedInterestsNarrow(string $accessToken, array $targeting): void
    {
        $typed = array_values(array_filter(array_map('strval', (array) ($targeting['interests'] ?? [])), fn ($w) => trim($w) !== ''));
        if ($typed === []) {
            return;
        }
        foreach (array_keys(self::TARGETING_SEARCH_TYPES) as $category) {
            if (! empty($targeting['detailed'][$category])) {
                return;
            }
        }
        foreach ($typed as $word) {
            if ($this->searchInterest($accessToken, $word) !== null) {
                return;
            }
        }

        throw new RuntimeException('None of the typed interests ('.implode(', ', array_slice($typed, 0, 5)).') is an interest on Meta, so the ad would reach everyone in your locations. Pick interests from the search above (e.g. Real estate, Apartment, Home loans), or clear the typed box. Words like 1BHK belong in the ad text.');
    }

    /**
     * Meta's targeting is by numeric interest ID, never a free-text name —
     * [Fact], documented Marketing API contract. This resolves each
     * tenant-supplied interest keyword via the Targeting Search API and
     * takes the FIRST result, a best-effort heuristic disclosed the same
     * way as MetaLeadWebhookHandler's field-name matching: reasonable,
     * not guaranteed to pick the interest the tenant meant among several
     * similarly-named ones. A keyword with zero matches is silently
     * dropped (logged) rather than failing the whole launch.
     *
     * @return array{id: string, name: string}|null
     */
    private function searchInterest(string $accessToken, string $keyword): ?array
    {
        try {
            $response = Http::withToken($accessToken)->timeout(10)->get(
                'https://graph.facebook.com/'.self::API_VERSION.'/search',
                ['type' => 'adinterest', 'q' => $keyword, 'limit' => 1]
            );
        } catch (Throwable $e) {
            Log::warning("MetaAdsService: interest search unreachable for '{$keyword}'.", ['exception' => $e->getMessage()]);

            return null;
        }

        if ($response->failed()) {
            Log::warning("MetaAdsService: interest search rejected for '{$keyword}'.", ['error' => $response->json('error.message')]);

            return null;
        }

        $first = $response->json('data.0');

        if (! $first) {
            Log::warning("MetaAdsService: no Meta interest match for '{$keyword}' — dropped from targeting.");

            return null;
        }

        return ['id' => (string) $first['id'], 'name' => (string) ($first['name'] ?? $keyword)];
    }

    /**
     * QA fixes (2026-10-14) — the instant (lead) forms of the account's connected Page,
     * for the ad wizard's form picker. Empty when no Page is connected or Meta refuses.
     *
     * @return list<array{id: string, name: string, status: string}>
     */
    public function leadForms(\App\Models\Account $account, ?int $pageId = null): array
    {
        // 2026-12-13: the chosen Page's forms (a form only works on the Page it belongs to).
        $page = SocialAccount::query()->where('account_id', $account->id)->where('provider', 'meta')
            ->where('asset_type', 'facebook_page')->where('health_status', SocialAccount::HEALTH_CONNECTED)
            ->when($pageId !== null, fn ($q) => $q->whereKey($pageId), fn ($q) => $q->orderBy('id'))->first();
        if ($page === null || ! $page->access_token) {
            return [];
        }
        try {
            $response = Http::withToken((string) $page->access_token)->timeout(15)
                ->get('https://graph.facebook.com/'.self::API_VERSION."/{$page->provider_id}/leadgen_forms", ['fields' => 'id,name,status', 'limit' => 100]);
        } catch (Throwable) {
            throw \Illuminate\Validation\ValidationException::withMessages(['facebook_page_id' => 'Could not reach Meta. Refresh forms to retry.']);
        }
        if (!$response->successful() || !is_array($response->json('data'))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['facebook_page_id' => 'Could not list instant forms. Check access to the Facebook Page and refresh.']);
        }

        return collect((array) $response->json('data', []))
            ->map(fn ($f) => ['id' => (string) ($f['id'] ?? ''), 'name' => (string) ($f['name'] ?? ''), 'status' => (string) ($f['status'] ?? '')])
            ->filter(fn ($f) => $f['id'] !== '' && strtoupper($f['status']) !== 'ARCHIVED')
            ->values()
            ->all();
    }

    /**
     * @param array{image_url: string|null, headline: string, primary_text: string} $creative
     */
    private function createAdCreative(string $adAccountId, string $accessToken, ?SocialAccount $page, array $creative, string $objective, ?string $instagramActorId = null): string
    {
        if (! $page) {
            throw new RuntimeException('A connected Facebook Page is required to build ad creative. Connect one from the Social Hub first.');
        }

        // [Hypothesis]: object_story_spec.link_data.picture accepts a
        // public image URL directly per Meta's documented AdCreative
        // contract, avoiding a separate /act_X/adimages upload step.
        // Video creatives are uploaded separately in createVideoCreative().
        // Step 4: WHATSAPP_MESSAGE is the documented CTA type for
        // Click-to-WhatsApp creatives — [Hypothesis], same disclosure
        // tier as the rest of this method. The 'link' field is left
        // pointing at the Page (same as every other objective here);
        // for a WHATSAPP destination_type, Meta's documented behavior is
        // that the ad's actual click destination is derived from the
        // AdSet's destination_type/promoted_object, not this link —
        // this field is effectively unused for CLICK_TO_WHATSAPP but
        // Meta's AdCreative schema still requires link_data.link to be
        // present, so a harmless placeholder is kept rather than adding
        // creative-shape branching this method doesn't otherwise need.
        $allowedCtas = self::CALL_TO_ACTIONS[$objective] ?? ['LEARN_MORE'];
        $cta = in_array($creative['call_to_action'] ?? null, $allowedCtas, true) ? $creative['call_to_action'] : $allowedCtas[0];

        // For lead ads the link identifies the advertiser's site. The CTA still opens the instant form.
        $link = ! empty($creative['link_url']) && ! in_array($objective, ['MESSAGES', 'CLICK_TO_WHATSAPP'], true)
            ? (string) $creative['link_url']
            : 'https://www.facebook.com/'.$page->provider_id;

        $format = $creative['format'] ?? 'single';
        if ($format === 'post') {
            return $this->createdId($this->post($accessToken, "/{$adAccountId}/adcreatives", [
                'name' => $creative['headline'], 'object_story_id' => $page->provider_id.'_'.$creative['post_id'],
            ]));
        }
        if (! empty($creative['video_url'])) {
            return $this->createVideoCreative($adAccountId, $accessToken, $page, $creative, $objective, $cta, $link, $instagramActorId);
        }

        $linkData = [
            'message' => $creative['primary_text'],
            'name' => $creative['headline'],
            'link' => $link,
            'call_to_action' => array_filter([
                'type' => $cta,
                // QA fixes (2026-10-14): the instant form a lead ad opens.
                'value' => $objective === 'LEAD_GENERATION' && ! empty($creative['lead_gen_form_id'])
                    ? ['lead_gen_form_id' => (string) $creative['lead_gen_form_id']]
                    : null,
            ], fn ($v) => $v !== null),
        ];

        if (! empty($creative['image_url'])) {
            $linkData['picture'] = $creative['image_url'];
        }
        if ($objective === 'APP_PROMOTION') {
            $linkData['call_to_action']['value'] = ['link' => $link];
        }
        if ($format === 'carousel') {
            $linkData['multi_share_optimized'] = false;
            foreach ($creative['cards'] as $card) {
                $child = ['picture' => $card['image_url'], 'name' => $card['headline'], 'link' => $card['link_url'] ?? $link,
                    'call_to_action' => $linkData['call_to_action']];
                $linkData['child_attachments'][] = $child;
            }
        }
        if ($format === 'collection') {
            $linkData['collection_thumbnails'] = AdCreativeOptions::thumbnails($creative);
        }
        if ($format === 'catalog') {
            unset($linkData['call_to_action']);
        }

        // 2026-10-19 (like Connexxa) — Click-to-WhatsApp chat start: the greeting the business
        // sends first and the text pre-filled in the customer's chat box.
        $welcome = self::welcomeMessageSpec($objective, $creative);
        if ($welcome !== null) {
            $linkData['page_welcome_message'] = $welcome;
        }

        $response = $this->post($accessToken, "/{$adAccountId}/adcreatives", [
            'name' => $creative['headline'],
            ...($format === 'catalog' ? ['object_type' => 'SHARE'] : []),
            'object_story_spec' => array_filter([
                'page_id' => $page->provider_id,
                // object_story_spec.instagram_user_id (was instagram_actor_id before v22) = the
                // connected Instagram business account, so Instagram placements
                // show the tenant's own IG identity (Meta otherwise falls back to
                // the Page). Sent only when an Instagram asset is connected.
                'instagram_user_id' => $instagramActorId,
                'link_data' => $linkData,
            ], fn ($v) => $v !== null),
        ]);

        return $this->createdId($response);
    }

    /**
     * 2026-12-02 — a video ad. Meta needs the video uploaded to the ad account first (POST act_x/advideos with
     * file_url, a public URL of the uploaded file) and a cover image: the one uploaded with the ad, else the
     * thumbnail Meta made for the video. [Fact] documented AdCreative video_data contract.
     */
    private function createVideoCreative(string $adAccountId, string $accessToken, SocialAccount $page, array $creative, string $objective, string $cta, string $link, ?string $instagramActorId): string
    {
        $videoId = $this->createdId($this->post($accessToken, "/{$adAccountId}/advideos", [
            'file_url' => (string) $creative['video_url'],
            'name' => $creative['headline'],
        ]));

        $cover = $creative['image_url'] ?? null;
        if (empty($cover)) {
            try {
                $cover = Http::withToken($accessToken)->timeout(10)
                    ->get('https://graph.facebook.com/'.self::API_VERSION."/{$videoId}", ['fields' => 'picture'])
                    ->json('picture');
            } catch (Throwable) {
                $cover = null;
            }
        }
        if (empty($cover)) {
            throw new RuntimeException('Meta has not made a cover image for the video yet. Add a cover image (thumbnail) for the video ad and launch again.');
        }

        $value = match (true) {
            $objective === 'LEAD_GENERATION' && ! empty($creative['lead_gen_form_id']) => ['lead_gen_form_id' => (string) $creative['lead_gen_form_id'], 'link' => $link],
            $objective === 'CLICK_TO_WHATSAPP' => ['app_destination' => 'WHATSAPP'],
            default => ['link' => $link],
        };

        $response = $this->post($accessToken, "/{$adAccountId}/adcreatives", [
            'name' => $creative['headline'],
            'object_story_spec' => array_filter([
                'page_id' => $page->provider_id,
                'instagram_user_id' => $instagramActorId,
                'video_data' => array_filter([
                    'video_id' => $videoId,
                    'collection_thumbnails' => ($creative['format'] ?? '') === 'collection' ? AdCreativeOptions::thumbnails($creative) : null,
                    'image_url' => (string) $cover,
                    'title' => $creative['headline'],
                    'message' => $creative['primary_text'],
                    'call_to_action' => ['type' => $cta, 'value' => $value],
                    'page_welcome_message' => self::welcomeMessageSpec($objective, $creative),
                ], fn ($v) => $v !== null),
            ], fn ($v) => $v !== null),
        ]);

        return $this->createdId($response);
    }

    /**
     * 2026-10-19 — `link_data.page_welcome_message` for a Click-to-WhatsApp creative:
     * Meta's "visual editor" welcome-message JSON (greeting + autofill message). [Hypothesis],
     * same disclosure tier as the rest of the creative: the documented shape of messaging-ad
     * welcome messages. Null when neither text is set or the ad is not Click-to-WhatsApp, so
     * every other ad is built exactly as before.
     *
     * @param  array<string, mixed>  $creative
     */
    public static function welcomeMessageSpec(string $objective, array $creative): ?string
    {
        $greeting = trim((string) ($creative['welcome_message'] ?? ''));
        $autofill = trim((string) ($creative['autofill_message'] ?? ''));

        if ($objective !== 'CLICK_TO_WHATSAPP' || ($greeting === '' && $autofill === '')) {
            return null;
        }

        return (string) json_encode([
            'type' => 'VISUAL_EDITOR',
            'version' => 2,
            'landing_screen_type' => 'welcome_message',
            'media_type' => 'text',
            'text_format' => [
                'customer_action_type' => 'autofill_message',
                'message' => array_filter([
                    'text' => $greeting !== '' ? $greeting : null,
                    'autofill_message' => $autofill !== '' ? ['content' => $autofill] : null,
                ], fn ($v) => $v !== null),
            ],
            'user_edit' => false,
            'surface' => 'visual_editor_new',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function createAd(string $adAccountId, string $accessToken, string $metaAdsetId, ?string $creativeId, string $name, ?array $flexible, string $pageId, ?string $instagramId): string
    {
        $response = $this->post($accessToken, "/{$adAccountId}/ads", [
            'name' => AdCampaign::launchAdName($name),
            'adset_id' => $metaAdsetId,
            'creative' => $flexible ? ['name' => $flexible['headline'], 'object_story_spec' => array_filter([
                'page_id' => $pageId, 'instagram_user_id' => $instagramId,
            ])] : ['creative_id' => $creativeId],
            ...($flexible ? ['creative_asset_groups_spec' => AdCreativeOptions::flexible($flexible)] : []),
            'status' => 'ACTIVE',
        ]);

        return $this->createdId($response);
    }

    private function setCampaignStatus(AdCampaign $campaign, string $status): void
    {
        $accessToken = $campaign->socialAccount?->access_token;

        if (! $accessToken) {
            throw new RuntimeException("AdCampaign #{$campaign->id} has no reachable Ad Account access token.");
        }

        $connections = app(SocialConnectionService::class);
        $connections->assertUsable($campaign->socialAccount, 'ads.status');

        try {
            $this->post($accessToken, "/{$campaign->meta_campaign_id}", ['status' => $status]);
        } catch (AdProviderOutcomeUnknown $e) {
            $this->noteProviderError($campaign, 'Meta did not confirm the status change (no response). Check Meta Ads Manager; repeating a pause/resume is safe.');

            throw $e;
        } catch (ProviderRequestFailed $e) {
            $this->noteProviderError($campaign, self::safeProviderError('status change', $e));

            if (self::isMissingObject($e)) {
                AdCampaign::query()->whereKey($campaign->id)->whereIn('status', [AdCampaign::STATUS_ACTIVE, AdCampaign::STATUS_PAUSED])
                    ->update(['status' => AdCampaign::STATUS_UNAVAILABLE, 'updated_at' => now()]);

                throw new AdCampaignConflict(
                    'Meta reports this campaign no longer exists or cannot be loaded. It was marked unavailable; no further changes are sent for it.',
                    'AD_CAMPAIGN_UNAVAILABLE',
                    409,
                    $campaign->refresh(),
                );
            }

            $connections->escalate($campaign->socialAccount, $e, 'ads.status');
        }
    }

    private function noteProviderError(AdCampaign $campaign, string $error): void
    {
        AdCampaign::query()->whereKey($campaign->id)->update([
            'last_provider_error' => mb_substr($error, 0, 255),
            'last_provider_error_at' => now(),
        ]);
    }

    /**
     * Meta's "object does not exist / cannot be loaded" (code 100, subcode 33)
     * — [Fact] a documented Graph API error; it also covers "missing
     * permissions", so the local state is UNAVAILABLE rather than "deleted".
     */
    private static function isMissingObject(ProviderRequestFailed $e): bool
    {
        $error = $e->errorBody['error'] ?? [];

        return (int) ($error['code'] ?? 0) === 100 && (int) ($error['error_subcode'] ?? 0) === 33;
    }

    /** A stored/returned summary of a Meta rejection: HTTP status + Meta code only, never Meta's raw text. */
    private static function safeProviderError(string $operation, ProviderRequestFailed $e): string
    {
        $code = $e->errorBody['error']['code'] ?? null;
        $summary = sprintf('Meta rejected the %s (HTTP %d%s).', $operation, $e->httpStatus, is_numeric($code) ? ', code '.(int) $code : '');
        $reason = self::metaUserMessage($e);

        return $reason !== null ? $summary.' '.$reason : $summary;
    }

    /**
     * 2026-12-13 (owner: launches failed with only "HTTP 400, code 100"): Meta's own explanation for the
     * person using the app (`error_user_title` / `error_user_msg`, e.g. "Locations overlap ..."). Only those
     * two fields — never the technical `message` (it can carry fbtrace ids and request detail).
     */
    private static function metaUserMessage(ProviderRequestFailed $e): ?string
    {
        $error = $e->errorBody['error'] ?? [];
        $parts = [];
        foreach (['error_user_title', 'error_user_msg'] as $field) {
            $text = is_string($error[$field] ?? null) ? trim((string) preg_replace('/\s+/', ' ', strip_tags($error[$field]))) : '';
            if ($text !== '' && ! in_array($text, $parts, true)) {
                $parts[] = rtrim($text, '.:');
            }
        }

        return $parts === [] ? null : mb_substr(implode(': ', $parts), 0, 400).'.';
    }

    /** A 2xx without an id means Meta may or may not have created the object. */
    private function createdId(array $response): string
    {
        $id = $response['id'] ?? null;

        if (! is_scalar($id) || (string) $id === '') {
            throw new AdProviderOutcomeUnknown('Meta did not return an id for the created object.');
        }

        return (string) $id;
    }

    /**
     * Graph API's Marketing endpoints take `application/x-www-form-urlencoded`
     * POSTs, but any non-scalar parameter (targeting, object_story_spec,
     * promoted_object, special_ad_categories, creative, ...) must be a
     * JSON-encoded STRING field, not PHP-style bracket-notation form
     * fields — [Fact], documented Marketing API convention (the same
     * encoding Meta's own official SDKs apply before sending). Every
     * array value in $body is JSON-encoded here for that reason; scalar
     * values (name, status, campaign_id, ...) are sent as-is.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function post(string $accessToken, string $path, array $body): array
    {
        $encodedBody = array_map(
            fn (mixed $value) => is_array($value) ? json_encode($value) : $value,
            $body
        );

        try {
            $response = Http::asForm()->withToken($accessToken)->timeout(20)->post(
                'https://graph.facebook.com/'.self::API_VERSION.$path,
                $encodedBody
            );
        } catch (Throwable $e) {
            // Phase 10 Task 2 — a write whose response never arrived may still
            // have been applied: outcome unknown, never retried.
            throw new AdProviderOutcomeUnknown("Could not reach Meta ({$path}).", previous: $e);
        }

        if ($response->serverError()) {
            throw new AdProviderOutcomeUnknown("Meta did not confirm the request to {$path} (HTTP {$response->status()}).");
        }

        if ($response->failed()) {
            // Same message as before; also carries Meta's `error` object so
            // the caller can ask whether the connection itself failed.
            throw ProviderRequestFailed::fromResponse($response, "Meta rejected the request to {$path}.");
        }

        return $response->json() ?? [];
    }
}
