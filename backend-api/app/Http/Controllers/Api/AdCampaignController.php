<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AdCampaign;
use App\Models\AdCampaignDailyMetric;
use App\Models\AdCampaignDraft;
use App\Models\AdLandingPage;
use App\Models\Lead;
use App\Models\SocialAccount;
use App\Services\Ads\Exceptions\AdCampaignConflict;
use App\Services\Ads\Exceptions\AdProviderOutcomeUnknown;
use App\Services\Ads\MetaAdsService;
use App\Services\Ads\MetaAdDelivery;
use App\Services\Ads\AdCreativeOptions;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Services\SocialAuth\Exceptions\SocialConnectionException;
use RuntimeException;

/**
 * Social Media Marketing & Meta Ads Automation Expansion — Phase 3.
 * Meta Ads Launcher.
 *
 * DISCLOSED DEVIATION from the literal spec: the spec's launch() payload
 * lists `account_id` as a request field. Every other endpoint in this
 * codebase (SocialAuthController, WhatsAppController, ...) deliberately
 * NEVER trusts a client-supplied account_id for tenant resolution —
 * TenantIsolationMiddleware's own docblock states this explicitly
 * ("account_id is resolved from the authenticated user server-side;
 * never accepted from the client"), and it is what lets a Super Admin
 * safely act on a chosen tenant via ?account_id= without a malicious or
 * buggy client being able to spoof a DIFFERENT tenant's account_id in a
 * POST body. This controller follows that same established security
 * model via ResolvesTenantAccount::requireAccount() (honors ?account_id=
 * for Super Admin, the header tenant selector for everyone else) instead
 * of reading `account_id` out of the request body — see the Phase 3
 * audit report for this deviation's full reasoning.
 */
class AdCampaignController extends Controller
{
    use ResolvesTenantAccount;

    /** ₹1 crore a day / ₹10 crore in total — inside ad_campaigns.daily_budget decimal(10,2) and lifetime_budget decimal(12,2). */
    private const MAX_DAILY_BUDGET = 10000000;

    private const MAX_LIFETIME_BUDGET = 100000000;

    /** GET /api/social/ads */
    public function index(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);

        // 2026-12-05 elephant test: this returned every campaign (3,000 → 2.4 MB). Now a page (default 50,
        // max 100) with the name search and status filter applied in the database.
        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'string', Rule::in(AdCampaign::STATUSES)],
        ]);

        $page = AdCampaign::query()->forAccount($account->id)
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when(trim((string) ($data['search'] ?? '')), fn ($q, $term) => $q->where('name', 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->latest()->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 50));
        $counts = $this->capturedLeads($account->id, $page->getCollection());
        $reports = $this->reports($account->id, $page->getCollection()->pluck('id')->all());
        $page->through(fn (AdCampaign $c) => $this->present($c) + [
            'crm_leads' => $counts[$c->id] ?? null,
            'report' => $reports[$c->id] ?? null,
        ]);

        return response()->json($page);
    }

    /** All-time Instant Lead submissions. Never use this for Meta CPL, billing or pause rules. */
    private function capturedLeads(int $accountId, \Illuminate\Support\Collection $rows): array
    {
        $ids = $rows->pluck('meta_ad_id')->filter()->unique();
        if ($ids->isEmpty()) {
            return [];
        }
        // A duplicate match even outside this page is ambiguous, just as in Instant Lead CRM.
        $unique = AdCampaign::forAccount($accountId)->whereIn('meta_ad_id', $ids)
            ->groupBy('meta_ad_id')->havingRaw('COUNT(*) = 1')->pluck('meta_ad_id');
        $totals = Lead::forAccount($accountId)->where('provider', 'meta')->whereIn('ad_id', $unique)
            ->selectRaw('ad_id, COUNT(*) as submissions')->groupBy('ad_id')->pluck('submissions', 'ad_id');
        $counts = [];
        foreach ($rows as $campaign) {
            if ($unique->containsStrict($campaign->meta_ad_id)) {
                $counts[$campaign->id] = (int) ($totals[$campaign->meta_ad_id] ?? 0);
            }
        }
        return $counts;
    }

    private function reports(int $accountId, array $ids): array
    {
        $today = now();
        $to = $today->toDateString();
        $from = $today->subDays(29)->toDateString();
        return AdCampaignDailyMetric::totals($accountId, $from, $to, $ids)->map(fn ($row) => [
            'from' => $from,
            'to' => $to,
            'spend' => round((float) $row->spend, 2),
            'impressions' => (int) $row->impressions,
            'leads' => (int) $row->meta_leads,
            'refreshed_at' => Carbon::parse($row->refreshed_at)->toIso8601String(),
        ])->all();
    }

    /** Only local campaign IDs are accepted. Resolve Meta IDs and tokens within the tenant. */
    public function delivery(Request $request, MetaAdDelivery $delivery): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $input = $request->validate([
            'ids' => ['required', 'string', 'max:950', 'regex:/^[1-9][0-9]{0,17}(,[1-9][0-9]{0,17}){0,49}$/D'],
            'refresh' => ['sometimes', 'boolean'],
        ]);
        $rows = AdCampaign::forAccount($account->id)
            ->whereIn('id', explode(',', $input['ids']))
            ->whereIn('status', [AdCampaign::STATUS_ACTIVE, AdCampaign::STATUS_PAUSED])
            ->with(['socialAccount' => fn ($q) => $q->forAccount($account->id)->ofAssetType('meta_ad_account')])
            ->get(['id', 'account_id', 'social_account_id', 'meta_ad_id', 'status']);

        $counts = $this->capturedLeads($account->id, $rows);
        $reports = $this->reports($account->id, $rows->pluck('id')->all());
        $results = $delivery->read($rows, $request->boolean('refresh'));
        foreach ($results as $i => $result) {
            $results[$i]['crm_leads'] = $counts[$result['campaign_id']] ?? null;
            $results[$i]['report'] = $reports[$result['campaign_id']] ?? null;
        }
        return response()->json(['data' => $results])
            ->header('Cache-Control', 'private, no-store');
    }

    /** GET /api/social/ads/lead-forms — QA fixes (2026-10-14): the connected Page's instant forms. */
    public function leadForms(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);

        return response()->json(['data' => app(MetaAdsService::class)->leadForms($account, $this->chosenAsset($request, 'facebook_page_id'))]);
    }

    /** GET /api/social/ads/assets — 2026-12-13: the connected ad accounts and Pages to choose from in the launch form. */
    public function assets(Request $request, MetaAdsService $service): JsonResponse
    {
        $account = $this->requireTargetAccount($request);

        return response()->json(['data' => $service->adAssets($account)]);
    }

    public function pageSetup(Request $request, MetaAdsService $service): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $input = $request->validate(['facebook_page_id' => ['required', 'integer', 'min:1']]);
        $page = SocialAccount::query()->forAccount($account->id)->ofAssetType('facebook_page')->findOrFail($input['facebook_page_id']);

        return response()->json(['data' => $service->pageSetup($page)])->header('Cache-Control', 'private, no-store');
    }

    public function creativeAssets(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $input = $request->validate(['connection' => ['required', 'integer', 'min:1'], 'kind' => ['required', 'in:adimages,advideos,published_posts,canvases']]);
        $edge = $input['kind'];
        $type = in_array($edge, ['adimages', 'advideos'], true) ? 'meta_ad_account' : 'facebook_page';
        $connection = SocialAccount::query()->forAccount($account->id)->ofAssetType($type)->where('provider', 'meta')->findOrFail($input['connection']);
        if ($connection->connectionStatus() !== 'connected' || !$connection->access_token) {
            return response()->json(['message' => 'Reconnect this asset in Social Accounts.'], 422);
        }
        $fields = match ($edge) {
            'adimages' => 'hash,name',
            'advideos' => 'id,title',
            'canvases' => 'id,name,is_published',
            'published_posts' => 'id,message',
        };
        try {
            $response = \Illuminate\Support\Facades\Http::withToken($connection->access_token)->timeout(8)
                ->get(\App\Support\MetaGraph::BASE_URL.'/'.rawurlencode($connection->provider_id).'/'.$edge, ['fields' => $fields, 'limit' => 50]);
            if ($response->successful() && is_array($response->json('data'))) {
                $items = [];
                foreach ($response->json('data') as $row) {
                    if ($edge === 'canvases' && empty($row['is_published'])) {
                        continue;
                    }
                    $id = (string) ($row['hash'] ?? $row['id'] ?? '');
                    if ($edge === 'published_posts') {
                        $id = \Illuminate\Support\Str::after($id, $connection->provider_id.'_');
                    }
                    if (preg_match($edge === 'adimages' ? '/^[a-f0-9]{32}$/iD' : '/^[1-9]\d{0,29}$/D', $id)) {
                        $items[] = ['id' => $id, 'name' => mb_substr((string) ($row['name'] ?? $row['title'] ?? $row['message'] ?? $id), 0, 90)];
                    }
                }
                return response()->json(['data' => $items])->header('Cache-Control', 'private, no-store');
            }
        } catch (\Throwable) {
            // Provider details and access tokens stay server-side.
        }
        return response()->json(['message' => 'Meta could not list these assets. Check permissions or enter an ID manually.'], 502);
    }

    /** An optional ?ad_account_id= / ?facebook_page_id= (a social_accounts id; ownership checked in MetaAdsService). */
    private function chosenAsset(Request $request, string $field): ?int
    {
        $value = $request->validate([$field => ['nullable', 'integer', 'min:1']])[$field] ?? null;

        return $value !== null ? (int) $value : null;
    }

    /**
     * POST /api/social/ads/launch
     *
     * Nothing is persisted until MetaAdsService::launch() has already
     * succeeded end-to-end on Meta's side (see that method's docblock) —
     * a RuntimeException from it (missing connected assets, Meta
     * rejecting the request, network failure, ...) is caught here and
     * returned as a 422 with Meta's own error message where available,
     * never a generic 500.
     */
    public function launch(Request $request, MetaAdsService $service): JsonResponse
    {
        $account = $this->requireTargetAccount($request);

        // 2026-12-13: launching a saved draft — deleted on success, keeps the reason on failure.
        // An unknown or another account's id is ignored (the launch itself is unaffected).
        $draftId = $request->validate(['draft_id' => ['nullable', 'integer', 'min:1']])['draft_id'] ?? null;
        $draft = $draftId !== null ? AdCampaignDraft::query()->forAccount($account->id)->find($draftId) : null;

        try {
            return $this->launchCampaign($request, $service, $account, $draft);
        } catch (ValidationException $e) {
            $this->noteDraftFailure($draft, collect($e->errors())->flatten()->first() ?? $e->getMessage());

            throw $e;
        }
    }

    private function launchCampaign(Request $request, MetaAdsService $service, Account $account, ?AdCampaignDraft $draft): JsonResponse
    {
        $data = $request->validate([
            'campaign_name' => ['required', 'string', 'max:255'],
            'objective' => ['required', 'string', Rule::in(AdCampaign::OBJECTIVES)],
            // Phase B (2026-10-15): a daily budget, or a total (lifetime) budget that needs an end date.
            'budget_type' => ['nullable', 'string', Rule::in([AdCampaign::BUDGET_DAILY, AdCampaign::BUDGET_LIFETIME])],
            // Red-team 2026-12-05: upper bounds inside the columns (decimal 10,2 / 12,2). Without them a huge
            // value was sent to Meta and then overflowed the column (SQL text in the 422) or, on SQLite, stored.
            'daily_budget' => ['required_unless:budget_type,'.AdCampaign::BUDGET_LIFETIME, 'nullable', 'numeric', 'min:1', 'max:'.self::MAX_DAILY_BUDGET],
            'lifetime_budget' => ['required_if:budget_type,'.AdCampaign::BUDGET_LIFETIME, 'nullable', 'numeric', 'min:1', 'max:'.self::MAX_LIFETIME_BUDGET],
            'start_time' => ['nullable', 'date', 'after_or_equal:-10 minutes'],
            'end_time' => ['required_if:budget_type,'.AdCampaign::BUDGET_LIFETIME, 'nullable', 'date', 'after:now', 'after:start_time'],
            'cpl_threshold' => ['nullable', 'numeric', 'min:0', 'max:'.self::MAX_DAILY_BUDGET],
            ...self::targetingRules(),
            'creative' => ['required', 'array'],
            ...AdCreativeOptions::rules(),
            'creative.image_url' => ['nullable', 'url'],
            'creative.headline' => ['required', 'string', 'max:255'],
            'creative.primary_text' => ['required', 'string', 'max:2000'],
            'creative.call_to_action' => ['nullable', 'string', Rule::in(array_unique(array_merge(...array_values(MetaAdsService::CALL_TO_ACTIONS))))],
            // QA fixes (2026-10-14): the instant form a lead-generation ad opens.
            'creative.lead_gen_form_id' => ['nullable', 'string', 'max:64', 'regex:/^[0-9]+$/'],
            // 2026-10-19 (like Connexxa): Click-to-WhatsApp chat start — the business's first
            // message and the text pre-filled in the customer's chat box.
            'creative.welcome_message' => ['nullable', 'string', 'max:500'],
            'creative.autofill_message' => ['nullable', 'string', 'max:200'],
            // 2026-12-02: where a Traffic / Sales ad sends people, a video ad, and a Sales ad's pixel + event.
            'creative.link_url' => ['nullable', Rule::requiredIf(fn () => !in_array($request->input('creative.format'), AdCreativeOptions::EXPERIENCES, true)
                && in_array($request->input('objective'), ['LEAD_GENERATION', 'TRAFFIC', 'SALES', 'APP_PROMOTION'], true)), 'url:http,https', 'max:2048'],
            'creative.video_url' => ['nullable', 'url', 'max:2048'],
            'pixel_id' => ['nullable', 'required_if:objective,SALES', 'string', 'max:64', 'regex:/^[0-9]+$/'],
            'conversion_event' => ['nullable', 'required_if:objective,SALES', 'string', Rule::in(MetaAdsService::CONVERSION_EVENTS)],
        ], [
            'creative.link_url.required_if' => 'Enter the advertiser’s website or landing page URL.',
            'pixel_id.required_if' => 'Choose the Meta pixel installed on your website.',
            'conversion_event.required_if' => 'Choose what counts as a sale (e.g. Purchase).',
        ]);

        AdCreativeOptions::validate($data);
        if ($data['objective'] === 'LEAD_GENERATION') {
            $host = rtrim((string) parse_url($data['creative']['link_url'], PHP_URL_HOST), '.');
            $prefix = url('/api/landing').'/';
            if (str_starts_with($data['creative']['link_url'], $prefix)) {
                $slug = substr($data['creative']['link_url'], strlen($prefix));
                if (!AdLandingPage::where('account_id', $account->id)->where('slug', $slug)->exists()) {
                    throw ValidationException::withMessages([
                        'creative.link_url' => 'This landing page is no longer published for this client. Generate a new page or enter your website.',
                    ]);
                }
            }
            if (preg_match('/(^|\.)(facebook\.com|fb\.com|fb\.me|instagram\.com)$/i', $host)) {
                throw ValidationException::withMessages([
                    'creative.link_url' => 'Use an external website or landing page for this lead ad, not a Facebook or Instagram link.',
                ]);
            }
        }
        self::assertHasLocation($data);
        $data = self::normalizeSchedule($data);

        // Phase 10 Task 2 — optional Idempotency-Key: a repeated launch replays the stored row.
        $requestKey = $this->idempotencyKey($request);
        $replayed = false;

        try {
            $campaign = $service->launch($account, $data, $requestKey, $replayed);
        } catch (SocialConnectionException $e) {
            // Phase 9 Task 2 — expired/revoked Meta connection: safe 409 with the reconnect path.
            $this->noteDraftFailure($draft, 'The Meta connection needs to be reconnected.');

            return $e->render();
        } catch (AdProviderOutcomeUnknown $e) {
            $this->noteDraftFailure($draft, 'Meta did not confirm the launch. Check Meta Ads Manager before launching again.');

            return $this->unconfirmed($e->campaign);
        } catch (\Illuminate\Database\QueryException $e) {
            throw $e; // a database error is a server error: never echoed to the client
        } catch (RuntimeException $e) {
            $this->noteDraftFailure($draft, $e->getMessage());

            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Only a launch that is live at Meta uses the draft up; a replayed failed / unconfirmed one keeps it.
        if (in_array($campaign->status, [AdCampaign::STATUS_ACTIVE, AdCampaign::STATUS_PAUSED], true)) {
            $draft?->delete();
        }

        return $replayed ? $this->replay($campaign) : response()->json(['message' => 'Campaign launched.', 'data' => $this->present($campaign)], 201);
    }

    private function noteDraftFailure(?AdCampaignDraft $draft, string $reason): void
    {
        $draft?->update(['last_error' => mb_substr($reason, 0, 500), 'last_error_at' => now()]);
    }

    /** Targeting + placement rules shared by launch() and reachEstimate(). */
    private static function targetingRules(): array
    {
        return [
            'targeting_specs' => ['required', 'array'],
            // 2026-12-13: which connected ad account / Facebook Page (social_accounts ids; own account checked in MetaAdsService).
            'ad_account_id' => ['nullable', 'integer', 'min:1'],
            'facebook_page_id' => ['nullable', 'integer', 'min:1'],
            'instagram_account_id' => ['nullable', 'integer', 'min:1'],
            // Countries, Meta locations (country / region / city keys from GET /social/ads/locations)
            // and/or pinned points with a radius — at least one, see assertHasLocation().
            // Red-team 2026-12-05: bounded — each interest is one Graph search, made in sequence.
            'targeting_specs.countries' => ['nullable', 'array', 'max:50'],
            'targeting_specs.countries.*' => ['string', 'size:2'],
            'targeting_specs.locations' => ['nullable', 'array', 'max:50'],
            'targeting_specs.locations.*.key' => ['required', 'string', 'max:64'],
            'targeting_specs.locations.*.type' => ['required', 'string', Rule::in(MetaAdsService::LOCATION_TYPES)],
            'targeting_specs.locations.*.name' => ['nullable', 'string', 'max:255'],
            // Meta: a radius around a city is 17-80 km (checked in assertHasLocation()). 2026-12-02: a pincode /
            // locality / city area takes 1-80 km (sent to Meta as an address with a radius).
            'targeting_specs.locations.*.radius_km' => ['nullable', 'integer', 'min:1', 'max:80', 'prohibited_unless:targeting_specs.locations.*.type,city,zip,neighborhood,subcity'],
            'targeting_specs.custom_locations' => ['nullable', 'array', 'max:50'],
            // 2026-12-02 (owner: "km area"): a typed address (e.g. "Vikhroli, Mumbai, India") instead of a point.
            'targeting_specs.custom_locations.*.address' => ['nullable', 'string', 'min:3', 'max:255'],
            'targeting_specs.custom_locations.*.latitude' => ['required_without:targeting_specs.custom_locations.*.address', 'nullable', 'numeric', 'between:-90,90'],
            'targeting_specs.custom_locations.*.longitude' => ['required_without:targeting_specs.custom_locations.*.address', 'nullable', 'numeric', 'between:-180,180'],
            // Meta: a radius around a pinned point is 1-80 km.
            'targeting_specs.custom_locations.*.radius_km' => ['required', 'integer', 'min:1', 'max:80'],
            'targeting_specs.custom_locations.*.name' => ['nullable', 'string', 'max:255'],
            'targeting_specs.gender' => ['nullable', 'string', Rule::in(MetaAdsService::GENDERS)],
            'placements' => ['nullable', 'array'],
            'placements.*' => ['string', 'distinct', Rule::in(array_keys(MetaAdsService::PLACEMENTS))],
            'targeting_specs.age_min' => ['required', 'integer', 'min:13', 'max:65'],
            'targeting_specs.age_max' => ['required', 'integer', 'min:13', 'max:65', 'gte:targeting_specs.age_min'],
            'targeting_specs.interests' => ['nullable', 'array', 'max:25'],
            'targeting_specs.interests.*' => ['string', 'max:100'],
            // 2026-12-02 — detailed targeting picked from Meta's search (GET /social/ads/targeting-search).
            'targeting_specs.detailed' => ['nullable', 'array'],
            ...collect(array_keys(MetaAdsService::TARGETING_SEARCH_TYPES))->flatMap(fn ($c) => [
                "targeting_specs.detailed.{$c}" => ['nullable', 'array', 'max:50'],
                "targeting_specs.detailed.{$c}.*.id" => ['required', 'string', 'max:64', 'regex:/^[0-9]+$/'],
                "targeting_specs.detailed.{$c}.*.name" => ['nullable', 'string', 'max:255'],
            ])->all(),
        ];
    }

    /**
     * One budget per campaign, schedule as Carbon. Meta: a daily budget with an end
     * date needs more than 24 hours between start and end.
     */
    private static function normalizeSchedule(array $data): array
    {
        $data['budget_type'] ??= AdCampaign::BUDGET_DAILY;
        $start = isset($data['start_time']) ? self::moment($data['start_time']) : null;
        $end = isset($data['end_time']) ? self::moment($data['end_time']) : null;

        if ($data['budget_type'] === AdCampaign::BUDGET_LIFETIME) {
            $data['daily_budget'] = 0;
        } else {
            $data['lifetime_budget'] = null;
            if ($end !== null && ($start ?? now())->copy()->addDay()->gte($end)) {
                throw ValidationException::withMessages(['end_time' => 'With a daily budget the campaign must run for more than 24 hours. Pick a later end date, or use a total budget.']);
            }
        }

        $data['start_time'] = $start;
        $data['end_time'] = $end;

        return $data;
    }

    /**
     * 2026-12-13: the form sends local time with its offset (e.g. 2026-12-14T12:00:00+05:30). The same moment
     * in the app's time zone, because Eloquent stores a date's wall-clock time without converting it.
     */
    private static function moment(string $value): Carbon
    {
        return Carbon::parse($value)->setTimezone(config('app.timezone'));
    }

    private static function assertHasLocation(array $data): void
    {
        $specs = $data['targeting_specs'];

        if (empty($specs['countries']) && empty($specs['locations']) && empty($specs['custom_locations'])) {
            throw ValidationException::withMessages(['targeting_specs.locations' => 'Choose at least one location.']);
        }
        foreach ($specs['locations'] ?? [] as $i => $location) {
            if (($location['type'] ?? null) === 'city' && isset($location['radius_km']) && (int) $location['radius_km'] < 17) {
                throw ValidationException::withMessages(["targeting_specs.locations.{$i}.radius_km" => 'Around a whole city Meta allows 17 to 80 km. For a smaller area, add the area or pincode itself with its km.']);
            }
        }
    }

    /**
     * POST /api/social/ads/reach-estimate — Meta's estimated audience size for
     * the targeting being built in the launch form. A read; never blocks a launch:
     * when Meta cannot estimate, `data` is null.
     */
    public function reachEstimate(Request $request, MetaAdsService $service): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $data = $request->validate(self::targetingRules() + [
            // 2026-12-02: with these, the answer also carries the estimated daily reach and results.
            'objective' => ['nullable', 'string', Rule::in(AdCampaign::OBJECTIVES)],
            'daily_budget' => ['nullable', 'numeric', 'min:1', 'max:'.self::MAX_DAILY_BUDGET], // red-team 2026-12-05
            'pixel_id' => ['nullable', 'string', 'max:64', 'regex:/^[0-9]+$/'],
            'conversion_event' => ['nullable', 'string', Rule::in(MetaAdsService::CONVERSION_EVENTS)],
        ]);
        self::assertHasLocation($data);

        try {
            return response()->json(['data' => $service->reachEstimate(
                $account,
                $data['targeting_specs'],
                $data['placements'] ?? [],
                $data['objective'] ?? null,
                isset($data['daily_budget']) ? (float) $data['daily_budget'] : null,
                array_filter(['pixel_id' => $data['pixel_id'] ?? null, 'conversion_event' => $data['conversion_event'] ?? null]),
                isset($data['ad_account_id']) ? (int) $data['ad_account_id'] : null,
                isset($data['facebook_page_id']) ? (int) $data['facebook_page_id'] : null,
            )]);
        } catch (SocialConnectionException $e) {
            return $e->render();
        } catch (\Illuminate\Database\QueryException $e) {
            throw $e; // a database error is a server error: never echoed to the client
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Phase 10 Task 2 — a repeated launch (same Idempotency-Key) never calls
     * Meta again; it reports the stored launch's own state.
     */
    private function replay(AdCampaign $campaign): JsonResponse
    {
        return match ($campaign->status) {
            AdCampaign::STATUS_LAUNCHING => (new AdCampaignConflict('This launch request is still being processed.', 'AD_LAUNCH_IN_PROGRESS', 409, $campaign))->respond($this->present(...)),
            AdCampaign::STATUS_FAILED => (new AdCampaignConflict('This launch request already failed at Meta. Start a new launch to try again.', 'AD_LAUNCH_FAILED', 422, $campaign))->respond($this->present(...)),
            AdCampaign::STATUS_UNCONFIRMED => $this->unconfirmed($campaign),
            default => response()->json(['message' => 'Campaign already launched for this request.', 'replayed' => true, 'data' => $this->present($campaign)]),
        };
    }

    private function unconfirmed(?AdCampaign $campaign): JsonResponse
    {
        return (new AdCampaignConflict(
            'Meta did not confirm the launch. It was not resent automatically — check Meta Ads Manager before launching again.',
            'AD_PROVIDER_OUTCOME_UNKNOWN',
            502,
            $campaign,
        ))->respond($this->present(...));
    }

    private function idempotencyKey(Request $request): ?string
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));

        if ($key === '') {
            return null;
        }

        if (mb_strlen($key) > 100 || preg_match('/^[A-Za-z0-9._:\-]+$/', $key) !== 1) {
            throw ValidationException::withMessages(['Idempotency-Key' => 'The Idempotency-Key header must be 1-100 letters, digits, ".", "_", ":" or "-".']);
        }

        return $key;
    }

    /**
     * GET /api/social/ads/account — owner request (2026-09-30): the connected
     * Meta ad account's currency, status, amount spent, spend cap and balance
     * (read from Meta; nothing is changed there).
     */
    public function account(Request $request, MetaAdsService $service): JsonResponse
    {
        $account = $this->requireTargetAccount($request);

        try {
            return response()->json(['data' => $service->adAccountInfo($account, $this->chosenAsset($request, 'ad_account_id'))])
                ->header('Cache-Control', 'private, no-store');
        } catch (SocialConnectionException $e) {
            return $e->render();
        } catch (\Illuminate\Database\QueryException $e) {
            throw $e; // a database error is a server error: never echoed to the client
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** GET /api/social/ads/locations?q= — Meta location search (countries, regions, cities) for the launch form. */
    public function locations(Request $request, MetaAdsService $service): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);

        try {
            return response()->json(['data' => $service->searchLocations($account, $data['q'])]);
        } catch (SocialConnectionException $e) {
            return $e->render();
        } catch (\Illuminate\Database\QueryException $e) {
            throw $e; // a database error is a server error: never echoed to the client
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** GET /api/social/ads/targeting-search?category=interests|work_positions|work_employers&q= — detailed targeting picker. */
    public function targetingSearch(Request $request, MetaAdsService $service): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $data = $request->validate([
            'category' => ['required', 'string', Rule::in(array_keys(MetaAdsService::TARGETING_SEARCH_TYPES))],
            'q' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        try {
            return response()->json(['data' => $service->searchTargeting($account, $data['category'], $data['q'])]);
        } catch (SocialConnectionException $e) {
            return $e->render();
        } catch (\Illuminate\Database\QueryException $e) {
            throw $e; // a database error is a server error: never echoed to the client
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** GET /api/social/ads/pixels — the ad account's Meta pixels, for a Sales ad. */
    public function pixels(Request $request, MetaAdsService $service): JsonResponse
    {
        $account = $this->requireTargetAccount($request);

        try {
            return response()->json(['data' => $service->pixels($account, $this->chosenAsset($request, 'ad_account_id'))]);
        } catch (SocialConnectionException $e) {
            return $e->render();
        } catch (\Illuminate\Database\QueryException $e) {
            throw $e; // a database error is a server error: never echoed to the client
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** POST /api/social/ads/{id}/pause — manual pause, distinct from the cron's auto-pause. */
    public function pause(Request $request, int $id, MetaAdsService $service): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $campaign = AdCampaign::query()->forAccount($account->id)->findOrFail($id);

        return $this->transition($campaign, AdCampaign::STATUS_PAUSED, $service, 'Campaign paused.', 'Campaign is already paused.');
    }

    /**
     * POST /api/social/ads/{id}/resume — clears any auto-pause record, since
     * a manual resume is an explicit tenant decision to override the guard
     * for now; CheckAdPerformanceRules will auto-pause it again on the next
     * cycle if the same rule still fires.
     */
    public function resume(Request $request, int $id, MetaAdsService $service): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $campaign = AdCampaign::query()->forAccount($account->id)->findOrFail($id);

        // Phase B: say why it cannot run (ended / payment due / spending limit) instead of
        // resuming a campaign Meta will not deliver.
        if ($campaign->status === AdCampaign::STATUS_PAUSED && ($blocker = $service->resumeBlocker($campaign))) {
            return response()->json(['message' => $blocker, 'error_code' => 'AD_CAMPAIGN_CANNOT_RUN', 'data' => $this->present($campaign)], 422);
        }

        return $this->transition($campaign, AdCampaign::STATUS_ACTIVE, $service, 'Campaign resumed.', 'Campaign is already active.');
    }

    /**
     * PATCH /api/social/ads/{id}/budget — Phase B: change the campaign's budget (daily
     * or total, whichever it was launched with) and optionally move its end date.
     */
    public function updateBudget(Request $request, int $id, MetaAdsService $service): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $campaign = AdCampaign::query()->forAccount($account->id)->findOrFail($id);

        $data = $request->validate([
            'budget' => ['required', 'numeric', 'min:1', 'max:'.($campaign->budget_type === AdCampaign::BUDGET_LIFETIME ? self::MAX_LIFETIME_BUDGET : self::MAX_DAILY_BUDGET)],
            'end_time' => ['nullable', 'date', 'after:now'],
        ]);
        $endTime = isset($data['end_time']) ? self::moment($data['end_time']) : null;

        if (! $campaign->isLifetimeBudget() && $endTime !== null && ($campaign->start_time ?? $campaign->created_at)->copy()->addDay()->gte($endTime)) {
            throw ValidationException::withMessages(['end_time' => 'With a daily budget the campaign must run for more than 24 hours.']);
        }

        try {
            $campaign = $service->updateBudget($campaign, (float) $data['budget'], $endTime);
        } catch (SocialConnectionException $e) {
            return $e->render();
        } catch (AdCampaignConflict $e) {
            return $e->respond($this->present(...));
        } catch (AdProviderOutcomeUnknown) {
            return (new AdCampaignConflict('Meta did not confirm the budget change. Check Meta Ads Manager before trying again.', 'AD_PROVIDER_OUTCOME_UNKNOWN', 502, $campaign->refresh()))->respond($this->present(...));
        } catch (\Illuminate\Database\QueryException $e) {
            throw $e; // a database error is a server error: never echoed to the client
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Budget updated.', 'data' => $this->present($campaign)]);
    }

    /**
     * Phase 10 Task 2 — pause/resume through MetaAdsService::changeStatus():
     * one change at a time, no Meta call when already in the target state,
     * status written only after Meta confirms, an unknown outcome never retried.
     */
    private function transition(AdCampaign $campaign, string $target, MetaAdsService $service, string $done, string $already): JsonResponse
    {
        try {
            $changed = $service->changeStatus($campaign, $target);
        } catch (SocialConnectionException $e) {
            // Phase 9 Task 2 — expired/revoked Meta connection: safe 409 with the reconnect path.
            return $e->render();
        } catch (AdCampaignConflict $e) {
            return $e->respond($this->present(...));
        } catch (AdProviderOutcomeUnknown) {
            return (new AdCampaignConflict(
                'Meta did not confirm the change, so the campaign status was left unchanged. Check Meta Ads Manager; repeating the action is safe.',
                'AD_PROVIDER_OUTCOME_UNKNOWN',
                502,
                $campaign->refresh(),
            ))->respond($this->present(...));
        } catch (\Illuminate\Database\QueryException $e) {
            throw $e; // a database error is a server error: never echoed to the client
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => $changed ? $done : $already, 'data' => $this->present($campaign)]);
    }

    /** PATCH /api/social/ads/{id}/cpl-threshold — Auto-Pause Rule Settings (frontend spec item 3). */
    public function updateCplThreshold(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $campaign = AdCampaign::query()->forAccount($account->id)->findOrFail($id);

        $data = $request->validate([
            'cpl_threshold' => ['nullable', 'numeric', 'min:0', 'max:'.self::MAX_DAILY_BUDGET],
        ]);

        $campaign->forceFill(['cpl_threshold' => $data['cpl_threshold']])->save();

        return response()->json(['message' => 'CPL threshold updated.', 'data' => $this->present($campaign)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(AdCampaign $campaign): array
    {
        return [
            'id' => $campaign->id,
            'meta_campaign_id' => $campaign->meta_campaign_id,
            'ad_account_id' => $campaign->social_account_id,
            'name' => $campaign->name,
            'objective' => $campaign->objective,
            'status' => $campaign->status,
            'daily_budget' => (float) $campaign->daily_budget,
            'budget_type' => $campaign->budget_type ?? AdCampaign::BUDGET_DAILY,
            'lifetime_budget' => $campaign->lifetime_budget !== null ? (float) $campaign->lifetime_budget : null,
            'start_time' => $campaign->start_time?->toIso8601String(),
            'end_time' => $campaign->end_time?->toIso8601String(),
            'has_ended' => $campaign->hasEnded(),
            'meta_stop_status' => $campaign->meta_stop_status,
            'launch_spec' => $campaign->launch_spec,
            'currency' => $campaign->currency,
            'cpl_threshold' => $campaign->cpl_threshold !== null ? (float) $campaign->cpl_threshold : null,
            'spend' => (float) $campaign->last_spend,
            'impressions' => $campaign->last_impressions,
            'leads' => $campaign->last_leads,
            'objective_results' => $campaign->last_objective_results,
            'cpl' => $campaign->last_cpl !== null ? (float) $campaign->last_cpl : null,
            'last_checked_at' => $campaign->last_checked_at?->toIso8601String(),
            'auto_paused_at' => $campaign->auto_paused_at?->toIso8601String(),
            'auto_pause_reason' => $campaign->auto_pause_reason,
            'last_provider_error' => $campaign->last_provider_error,
            'last_provider_error_at' => $campaign->last_provider_error_at?->toIso8601String(),
            'created_at' => $campaign->created_at?->toIso8601String(),
        ];
    }
}
