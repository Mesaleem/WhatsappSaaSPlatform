<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use App\Support\MetaGraph;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class AdOpportunitiesController extends Controller
{
    use ResolvesTenantAccount;

    public function __invoke(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $data = $request->validate(['ad_account_id' => ['required', 'integer', 'min:1'], 'refresh' => ['sometimes', 'boolean']]);
        $asset = SocialAccount::query()->forAccount($account->id)->ofAssetType('meta_ad_account')
            ->where('provider', 'meta')->findOrFail($data['ad_account_id']);
        if ($asset->connectionStatus() !== 'connected' || !$asset->access_token) {
            return response()->json(['message' => 'Reconnect this ad account in Social Accounts.'], 422);
        }
        $key = "meta:opportunities:{$account->id}:{$asset->id}:{$asset->provider_id}";
        $snapshot = $request->boolean('refresh') ? null : Cache::get($key);
        if (!$snapshot) {
            $base = MetaGraph::BASE_URL.'/'.rawurlencode($asset->provider_id);
            // Independent reads. Some accounts can see a score but have no access to the edge.
            $score = $this->read($asset, $base, 'opportunity_score');
            $edge = $this->read($asset, $base.'/recommendations', 'recommendations');
            $rows = $edge['data'] ?? null;
            $snapshot = [
                'score' => $this->points($score['opportunity_score'] ?? null),
                'suggestions' => is_array($rows) ? $this->suggestions($rows) : null,
                'checked_at' => now()->toIso8601String(),
            ];
            Cache::put($key, $snapshot, 180);
        }

        return response()->json(['data' => $snapshot])->header('Cache-Control', 'private, no-store');
    }

    private function read(SocialAccount $asset, string $url, string $fields): ?array
    {
        try {
            $result = Http::withToken($asset->access_token)->timeout(5)->get($url, ['fields' => $fields]);
            return $result->successful() && is_array($result->json()) ? $result->json() : null;
        } catch (ConnectionException) {
            return null;
        }
    }

    private function points(mixed $value): ?float
    {
        return is_numeric($value) && $value >= 0 && $value <= 100 ? (float) $value : null;
    }

    private function label(mixed $value, int $limit): string
    {
        if (!is_string($value) || preg_match('~https?://|access_token|EAA[A-Za-z0-9]{15,}~i', $value)) {
            return '';
        }
        return mb_substr(trim(strip_tags($value)), 0, $limit);
    }

    private function suggestions(array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $list = $row['recommendations'] ?? [$row];
            foreach (is_array($list) ? $list : [] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $content = is_array($item['content'] ?? null) ? $item['content'] : [];
                $title = $this->label($content['title'] ?? $item['title'] ?? null, 180);
                if ($title === '') {
                    $name = $this->label($item['recommendation_name'] ?? $item['recommendation_type'] ?? null, 100);
                    $title = ucfirst(strtolower(str_replace('_', ' ', $name)));
                }
                if ($title !== '') {
                    $items[] = [
                        'title' => $title,
                        'description' => $this->label($content['description'] ?? $item['description'] ?? null, 450),
                        'points' => $this->points($content['opportunity_score_lift'] ?? $item['opportunity_score_lift'] ?? null),
                    ];
                }
                if (count($items) >= 10) {
                    break 2;
                }
            }
        }
        return $items;
    }
}
