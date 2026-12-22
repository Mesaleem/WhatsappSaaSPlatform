<?php

namespace App\Services\Ai;

use App\Models\AdCampaign;
use App\Models\AdCampaignDailyMetric;
use App\Services\Ai\Billing\MeteredAiService;
use App\Services\Ai\Data\AiRequest;
use App\Services\Ai\Data\AiResponse;
use Illuminate\Validation\ValidationException;

final class CampaignAdvisor
{
    private const PARTS = ['performance', 'budget', 'audience', 'creative'];

    public function __construct(private readonly MeteredAiService $metered) {}

    public function analyse(AiAuthorization $auth, string $key, AdCampaign $campaign): array
    {
        $days = AdCampaignDailyMetric::forAccount($auth->account->id)
            ->where('ad_campaign_id', $campaign->id)
            ->where('metric_date', '>=', today()->subDays(6)->toDateString())
            ->where('metric_date', '<', today()->addDay()->toDateString())
            ->orderBy('metric_date')->get(['metric_date', 'spend', 'clicks', 'impressions', 'leads']);
        if (!$days->sum('impressions') && !$days->sum('spend') && !$days->sum('clicks') && !$days->sum('leads')) {
            throw ValidationException::withMessages(['campaign_id' => 'No recent delivery metrics. Wait for the next sync before requesting analysis.']);
        }
        $input = $campaign->only('objective', 'currency', 'daily_budget', 'lifetime_budget', 'cpl_threshold');
        $input['days'] = $days->map(fn ($d) => ['date' => $d->metric_date->toDateString()] + $d->only('spend', 'clicks', 'impressions', 'leads'));
        $request = new AiRequest(
            prompt: json_encode($input, JSON_THROW_ON_ERROR),
            system: 'Analyse only these aggregate Meta snapshots from the last seven days. Missing days are unknown and today may be partial. Leads are not sales or other objectives. No assumed demographics, sensitive targeting, promises or invented benchmarks. Return JSON with four short plain text strings. performance: quantify a supported observation. budget: compare costs to the configured limit if relevant and recommend a cautious action, never scale on thin data. audience: propose a broad, policy-safe experiment. creative: suggest one variable to test for this objective. State uncertainty. No links.',
            maxTokens: 850, temperature: 0.25, operation: CopywriterService::OPERATION, requiredKeys: self::PARTS
        );
        $result = $this->metered->generateStructured($auth, $request, $key, provider: app(AiManager::class)->adsProvider(), accept: static function (AiResponse $reply) {
            foreach (self::PARTS as $part) {
                $value = $reply->data[$part] ?? null;
                if (!is_string($value) || !trim($value) || mb_strlen($value) > 600 || preg_match('~https?://|www\.|<[^>]+>~i', $value)) {
                    return false;
                }
            }
            return true;
        });

        return ['days' => $days->count(), 'through' => $days->last()->metric_date->toDateString(),
            'advice' => array_intersect_key($result->response->data, array_flip(self::PARTS))];
    }
}
