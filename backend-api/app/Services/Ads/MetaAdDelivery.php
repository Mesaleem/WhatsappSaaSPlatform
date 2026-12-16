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
    private const SUMMARY = 'effective_status,insights.date_preset(today){impressions,date_start,spend,actions}';
    private const FIELDS = self::SUMMARY.',issues_info,ad_review_feedback,adset{start_time,end_time}';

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
                    $ids = array_column($group, 0);
                    // A single ad can be read directly. Avoid depending on a multi-ID response
                    // for an account with only one ad. Never use an arbitrary ID as a URL path.
                    $single = count($ids) === 1 && ctype_digit($ids[0]);
                    $url = MetaGraph::BASE_URL.'/'.($single ? $ids[0] : '');
                    foreach ([self::FIELDS, self::SUMMARY, 'effective_status'] as $fields) {
                        $seconds = min(6, (int) ($deadline - microtime(true)));
                        if ($seconds < 1) {
                            break;
                        }
                        $params = ['fields' => $fields];
                        if (!$single) {
                            $params['ids'] = implode(',', $ids);
                        }
                        $response = Http::withToken($token)->timeout($seconds)->get($url, $params);
                        $code = (int) $response->json('error.code');
                        if ($code === 190 || $response->status() === 401) {
                            $error = 'reconnect';
                            break;
                        }
                        if ($response->status() === 429 || in_array($code, [4, 17, 32, 613], true)) {
                            $error = 'rate_limit';
                            break;
                        }
                        if ($response->successful() && is_array($response->json())) {
                            $payload = $single ? [$ids[0] => $response->json()] : $response->json();
                            foreach ($ids as $id) {
                                $item = $payload[$id] ?? null;
                                if (is_string($item['effective_status'] ?? null) && ($item['effective_status'] !== '')
                                    && (string) ($item['id'] ?? $id) === $id) {
                                    $data[$id] ??= $item;
                                }
                            }
                            if (count($data) === count(array_unique($ids))) {
                                break;
                            }
                            continue;
                        }
                        $error = match (true) {
                            $code === 10, $code === 200, $response->status() === 403 => 'permission',
                            $code === 100, $response->status() === 404 => 'ad_access',
                            default => 'unavailable',
                        };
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

    public static function reportedLeads(array $actions): ?int
    {
        $counts = [];
        foreach ($actions as $action) {
            $type = $action['action_type'] ?? null;
            if (is_string($type) && is_numeric($action['value'] ?? null) && preg_match('/(^|[._])lead(gen)?([._]|$)/', $type)) {
                $counts[$type] = max($counts[$type] ?? 0, (int) $action['value']);
            }
        }
        return $counts['lead'] ?? ($counts ? max($counts) : null);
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
        // Meta can return multiple representations of the same lead. Prefer its aggregate
        // count and never sum overlapping actions or add CRM submissions to it.
        $now = now();
        return [
            'status' => $node['effective_status'],
            'checked_at' => $now->toIso8601String(),
            'timestamp' => $now->timestamp,
            'issues' => array_slice(array_values(array_unique($issues)), 0, 3),
            'impressions' => is_numeric($today['impressions'] ?? null) ? (int) $today['impressions'] : null,
            'spend' => is_numeric($today['spend'] ?? null) ? (float) $today['spend'] : null,
            'leads' => self::reportedLeads($today['actions'] ?? []),
            'report_date' => $today['date_start'] ?? null,
            'start_time' => $node['adset']['start_time'] ?? null,
            'end_time' => $node['adset']['end_time'] ?? null,
        ];
    }
}
