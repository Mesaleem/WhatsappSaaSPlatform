<?php

namespace App\Services\Ads;

use App\Models\AdCampaign;
use App\Models\AdCampaignDailyMetric;
use App\Services\SocialAuth\SocialConnectionStatus;
use App\Support\MetaGraph;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Reporting only. Historical spend must never feed today's pause rules. */
final class MetaCampaignHistory
{
    public function campaigns(): Builder
    {
        return AdCampaign::query()
            ->whereIn('status', [AdCampaign::STATUS_ACTIVE, AdCampaign::STATUS_PAUSED])
            ->whereNotNull('meta_campaign_id')
            ->with('socialAccount');
    }

    /** Returns the number of dated snapshots, or null if the read failed. */
    public function sync(AdCampaign $campaign, string $from, string $to): ?int
    {
        try {
            $asset = $campaign->socialAccount;
            $id = (string) $campaign->meta_campaign_id;
            if (!$asset || (int) $asset->account_id !== (int) $campaign->account_id
                || $asset->provider !== 'meta' || $asset->asset_type !== 'meta_ad_account'
                || $asset->connectionStatus() !== SocialConnectionStatus::CONNECTED
                || !$asset->access_token || !preg_match('/^[a-zA-Z0-9_-]+$/D', $id)) {
                return null;
            }

            $lock = Cache::lock('meta-history:'.$campaign->id, 30);
            if (!$lock->get()) {
                return null;
            }
            try {
                $query = [
                    'fields' => 'campaign_id,date_start,date_stop,spend,impressions,clicks,actions',
                    'time_range' => json_encode(['since' => $from, 'until' => $to]),
                    'time_increment' => 1,
                    'use_unified_attribution_setting' => 'true',
                    'limit' => 400,
                ];
                $days = [];
                for ($page = 0; $page < 4; $page++) {
                    $response = Http::withToken($asset->access_token)->withoutRedirecting()->timeout(5)
                        ->get(MetaGraph::BASE_URL.'/'.$id.'/insights', $query);
                    $rows = $response->json('data');
                    if (!$response->successful() || $response->json('error') || !is_array($rows) || !array_is_list($rows)) {
                        return null;
                    }
                    foreach ($rows as $row) {
                        $date = $row['date_start'] ?? null;
                        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                            || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8), (int) substr($date, 0, 4))
                            || $date < $from || $date > $to || isset($days[$date])
                            || ($row['date_stop'] ?? $date) !== $date || (string) ($row['campaign_id'] ?? '') !== $id
                            || !is_numeric($row['spend'] ?? null) || $row['spend'] < 0
                            || !is_numeric($row['impressions'] ?? null) || $row['impressions'] < 0
                            || (isset($row['clicks']) && (!is_numeric($row['clicks']) || $row['clicks'] < 0))
                            || !is_array($row['actions'] ?? [])) {
                            return null;
                        }
                        foreach ($row['actions'] ?? [] as $action) {
                            if (!is_string($action['action_type'] ?? null) || !is_numeric($action['value'] ?? null)) {
                                return null;
                            }
                        }
                        $days[$date] = MetaAdsService::dailyInsights($campaign, $row);
                    }
                    if (!$response->json('paging.next')) {
                        // Only write after validating the entire response, including pagination.
                        AdCampaignDailyMetric::recordDays($campaign, $days);
                        return count($days);
                    }
                    $cursor = $response->json('paging.cursors.after');
                    if (!is_string($cursor) || $cursor === '') {
                        return null;
                    }
                    $query['after'] = $cursor;
                }
                return null;
            } finally {
                $lock->release();
            }
        } catch (Throwable $e) {
            Log::warning('Meta history sync failed', ['campaign_id' => $campaign->id, 'type' => $e::class]);
            return null;
        }
    }
}
