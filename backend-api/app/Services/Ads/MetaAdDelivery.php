<?php

namespace App\Services\Ads;

use App\Services\SocialAuth\SocialConnectionStatus;
use App\Support\MetaGraph;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Read-only ad-level snapshots. The campaign switch, budget guard, attribution
 * and lifetime metrics remain independent of Meta's review/delivery pipeline.
 */
final class MetaAdDelivery
{
    private const FIELDS = 'effective_status,issues_info,ad_review_feedback,adset{start_time,end_time},insights.date_preset(today){impressions,date_start}';

    public function read(Collection $campaigns, bool $refresh): array
    {
        $results = [];
        $pending = [];
        foreach ($campaigns as $row) {
            $account = $row->socialAccount;
            $ad = (string) $row->meta_ad_id;
            $key = "ads:delivery:{$row->account_id}:{$row->social_account_id}:{$row->id}:{$ad}:{$row->status}";
            $snapshot = Cache::get($key);
            $results[$row->id] = [
                'campaign_id' => $row->id, 'ad_id' => $ad ?: null,
                'ad_account' => $account?->provider_id,
                'snapshot' => $snapshot, 'error' => null,
            ];
            if ($ad === '') {
                $results[$row->id]['error'] = 'no_ad';
            } elseif (!$account || $account->connectionStatus() !== SocialConnectionStatus::CONNECTED) {
                $results[$row->id]['error'] = 'reconnect';
            } elseif (!$snapshot || $snapshot['timestamp'] <= now()->timestamp - ($refresh ? 10 : 45)) {
                $pending[$account->id][$row->id] = [$ad, $key, $account];
            }
        }

        // Keep each token isolated. Limit the waiting time for clients with many ad accounts.
        $deadline = microtime(true) + 12;
        foreach ($pending as $group) {
            $account = reset($group)[2];
            $error = 'unavailable';
            $data = [];
            try {
                $token = $account->access_token;
                if (!$token) {
                    $error = 'reconnect';
                } else {
                    // Older/limited tokens may lack access to the optional insights or feedback fields.
                    foreach ([self::FIELDS, 'effective_status'] as $fields) {
                        $seconds = min(6, (int) ($deadline - microtime(true)));
                        if ($seconds < 1) {
                            break;
                        }
                        $response = Http::withToken($token)->timeout($seconds)->get(MetaGraph::BASE_URL.'/', [
                            'ids' => implode(',', array_column($group, 0)), 'fields' => $fields,
                        ]);
                        if ((int) $response->json('error.code') === 190) {
                            $error = 'reconnect';
                            break;
                        }
                        if ($response->successful() && is_array($response->json())) {
                            $data = $response->json();
                            break;
                        }
                        if ($response->status() !== 400 && $response->status() !== 403) {
                            break;
                        }
                    }
                }
            } catch (Throwable) {
                // Do not return provider payloads, exceptions or tokens to the browser.
            }

            foreach ($group as $id => [$ad, $key]) {
                $node = $data[$ad] ?? null;
                if (!is_array($node) || !is_string($node['effective_status'] ?? null)) {
                    $results[$id]['error'] = $error;
                    continue;
                }
                $snapshot = $this->snapshot($node);
                Cache::put($key, $snapshot, now()->addHours(12));
                $results[$id]['snapshot'] = $snapshot;
            }
        }

        return array_values($results);
    }

    private function snapshot(array $node): array
    {
        $messages = [];
        foreach ((array) ($node['issues_info'] ?? []) as $issue) {
            $messages[] = $issue['error_message'] ?? $issue['error_summary'] ?? null;
        }
        foreach ((array) ($node['ad_review_feedback']['global'] ?? []) as $reason) {
            $messages[] = $reason;
        }
        $issues = [];
        foreach ($messages as $text) {
            if (is_string($text) && trim($text) !== '' && !preg_match('/access_token|bearer\s|EAA[a-zA-Z0-9]{12}/i', $text)) {
                $issues[] = mb_substr(strip_tags($text), 0, 400);
            }
        }

        $today = $node['insights']['data'][0] ?? [];
        $now = now();
        return [
            'status' => $node['effective_status'],
            'checked_at' => $now->toIso8601String(),
            'timestamp' => $now->timestamp,
            'issues' => array_slice(array_values(array_unique($issues)), 0, 3),
            'impressions' => is_numeric($today['impressions'] ?? null) ? (int) $today['impressions'] : null,
            'report_date' => $today['date_start'] ?? null,
            'start_time' => $node['adset']['start_time'] ?? null,
            'end_time' => $node['adset']['end_time'] ?? null,
        ];
    }
}
