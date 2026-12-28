<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\AdCampaign;
use App\Models\Lead;
use App\Models\MessageBatch;
use App\Services\Batches\BatchException;
use App\Services\Batches\MessageBatchService;
use App\Services\Leads\LeadFollowUp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Social Media Marketing & Meta Ads Automation Expansion — Final Phase.
 *
 * Instant Lead CRM. NOT part of the literal Phase 1-4 spec
 * text; this final phase's production-polish audit item 3 explicitly
 * lists "/social/leads" as a page social_marketer must be able to reach,
 * but no backend route or frontend page for it existed anywhere before
 * this (verified: grep across app/Http/Controllers for any Lead-related
 * controller found nothing; Phase 2's Lead rows were only ever readable
 * indirectly, as synthetic 'lead:' threads inside SocialInboxController).
 * This surfaces the SAME Lead rows directly, as their own dedicated list/
 * detail view, gated on the same manage-social-leads permission tier as
 * the Inbox.
 *
 * A Lead Ad submission
 * is an immutable record of what Meta sent this app, and every mutable
 * part of its lifecycle (tenant_notified_at/lead_welcomed_at and their
 * error columns) is already written exclusively by
 * MetaLeadWebhookHandler, including user-confirmed message retries.
 */
class LeadController extends Controller
{
    use ResolvesTenantAccount;

    private const PER_PAGE_MAX = 100;

    /**
     * GET /api/social/leads — paginated, newest first. ?search matches
     * lead contact details, the originating campaign name or the ad ID.
     */
    public function index(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        // Red-team 2026-12-05: at least 1 — `per_page=-1` reached paginate(-1), which drops the LIMIT (every lead).
        $perPage = max(1, min((int) $request->integer('per_page', 20), self::PER_PAGE_MAX));

        $leads = $this->filtered($account->id, $request)->paginate($perPage);

        $leads->getCollection()->transform(fn (Lead $lead) => $this->present($lead));

        return response()->json($leads->toArray() + ['campaigns' => AdCampaign::forAccount($account->id)
            ->whereNotNull('meta_ad_id')->where('meta_ad_id', '<>', '')->latest('id')->limit(250)
            ->get(['id', 'name', 'meta_ad_id'])]);
    }

    /**
     * GET /api/social/leads/export?search=&format=csv|xlsx — 2026-12-02 (owner request). The list's
     * rows (same target account, same search, newest first), every page. Identifiers and contact
     * details only — never raw_field_data (the provider's verbatim payload).
     */
    public function export(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $account = $this->requireTargetAccount($request);
        $request->validate(['search' => ['nullable', 'string', 'max:255'], 'format' => ['nullable', 'in:csv,xlsx']]);

        $rows = $this->filtered($account->id, $request)->lazyInOrder(500)->map(function (Lead $lead) {
            $p = $this->present($lead);

            return [
                $p['id'], $p['lead_name'], $p['lead_phone'], $p['lead_email'], $p['platform'], $p['form_id'], $p['ad_id'],
                $lead->tenant_notified_at, $p['tenant_notify_error'], $lead->lead_welcomed_at, $p['lead_welcome_error'], $lead->created_at,
                $p['ad_name'], $p['campaign_name'],
            ];
        });

        return \App\Support\TabularExport::download($request, 'social-leads', [
            'ID', 'Name', 'Phone', 'Email', 'Platform', 'Form ID', 'Ad ID',
            'Owner notified at', 'Owner notify error', 'Welcomed at', 'Welcome error', 'Received at',
            'Ad name at launch', 'Campaign name',
        ], $rows, 'Leads');
    }

    /** Match historical submissions too. A shared form or Page cannot identify a specific ad. */
    private function withSourceAd(int $accountId): Builder
    {
        $ads = AdCampaign::query()->forAccount($accountId)
            ->whereNotNull('meta_ad_id')->where('meta_ad_id', '<>', '')
            ->selectRaw('meta_ad_id, MIN(name) as campaign_name')
            ->groupBy('meta_ad_id')->havingRaw('COUNT(*) = 1');

        $external = \Illuminate\Support\Facades\DB::table('external_meta_ads')->where('account_id', $accountId)
            ->select(['meta_ad_id', 'ad_name', 'campaign_name']);
        return Lead::query()
            ->forAccount($accountId)
            ->select('leads.*', 'external_ad.ad_name as imported_name')
            ->selectRaw('COALESCE(source_ad.campaign_name, external_ad.campaign_name) as campaign_name')
            ->leftJoinSub($external, 'external_ad', fn (JoinClause $join) => $join
                ->on('external_ad.meta_ad_id', '=', 'leads.ad_id')
                ->where('leads.provider', 'meta'))
            ->leftJoinSub($ads, 'source_ad', fn (JoinClause $join) => $join
                ->on('source_ad.meta_ad_id', '=', 'leads.ad_id')->where('leads.provider', 'meta'))
            ->with('socialAccount:id,asset_type,provider_id');
    }

    /** The list's query (account, ?search=, newest first) — shared by index and export. */
    private function filtered(int $accountId, Request $request): Builder
    {
        return $this->withSourceAd($accountId)
            ->when($request->filled('campaign_id'), function ($query) use ($request, $accountId) {
                $data = $request->validate(['campaign_id' => 'required|integer|min:1']);
                $campaign = AdCampaign::forAccount($accountId)->findOrFail($data['campaign_id']);
                $query->where('source_ad.meta_ad_id', (string) $campaign->meta_ad_id);
            })
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->string('search')->toString();
                $query->where(function ($q) use ($search) {
                    $q->where('lead_name', 'like', "%{$search}%")
                        ->orWhere('external_ad.ad_name', 'like', "%{$search}%")
                        ->orWhere('external_ad.campaign_name', 'like', "%{$search}%")
                        ->orWhere('lead_phone', 'like', "%{$search}%")
                        ->orWhere('lead_email', 'like', "%{$search}%")
                        ->orWhere('leads.ad_id', 'like', "%{$search}%")
                        ->orWhere('source_ad.campaign_name', 'like', "%{$search}%");
                });
            })
            ->latest('leads.created_at')
            ->orderByDesc('leads.id');
    }

    public function followUp(Request $request, LeadFollowUp $followUp): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        return $followUp->handle($request, $account, $this->filtered($account->id, $request));
    }

    public function followUps(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $rows = MessageBatch::query()->where('account_id', $account->id)->where('kind', LeadFollowUp::KIND)
            ->select(['id', 'title', 'status', 'total', 'sent_count', 'failed_count', 'stop_reason'])
            ->withCount(['items as skipped' => fn ($q) => $q->where('status', 'cancelled')])
            ->latest('id')->limit(20)->get();
        return response()->json(['data' => $rows]);
    }

    public function controlFollowUp(Request $request, int $id, MessageBatchService $service): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        MessageBatch::query()->where('account_id', $account->id)->where('kind', LeadFollowUp::KIND)->findOrFail($id);
        $action = $request->validate(['action' => 'required|in:pause,resume,stop'])['action'];
        try {
            $batch = $service->{$action}($account, $id);
        } catch (BatchException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
        return response()->json(['status' => $batch->status]);
    }

    public function retry(Request $request, int $id, \App\Services\Leads\MetaLeadWebhookHandler $handler): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $data = $request->validate(['target' => 'required|in:owner,welcome', 'confirm' => 'required|accepted']);
        $handler->retryNotice($account, $id, $data['target']);
        return $this->show($request, $id);
    }

    /** GET /api/social/leads/{id} — adds the full raw_field_data payload. */
    public function show(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $lead = $this->withSourceAd($account->id)->findOrFail($id);

        return response()->json([
            ...$this->present($lead),
            'raw_field_data' => $lead->raw_field_data,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Lead $lead): array
    {
        return [
            'id' => $lead->id,
            'platform' => $lead->socialAccount?->asset_type === 'instagram' ? 'instagram' : 'facebook',
            'form_id' => $lead->form_id,
            'ad_id' => $lead->ad_id,
            'campaign_name' => $lead->campaign_name,
            'ad_name' => $lead->imported_name ?? ($lead->campaign_name !== null ? AdCampaign::launchAdName($lead->campaign_name) : null),
            'lead_name' => $lead->lead_name,
            'lead_phone' => $lead->lead_phone,
            'lead_email' => $lead->lead_email,
            'tenant_notified_at' => $lead->tenant_notified_at?->toIso8601String(),
            'tenant_notify_error' => $lead->tenant_notify_error,
            'lead_welcomed_at' => $lead->lead_welcomed_at?->toIso8601String(),
            'lead_welcome_error' => $lead->lead_welcome_error,
            'created_at' => $lead->created_at?->toIso8601String(),
        ];
    }
}
