<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Social Media Marketing & Meta Ads Automation Expansion — Final Phase.
 * One calendar-day performance snapshot for one AdCampaign, upserted by
 * CheckAdPerformanceRules::evaluate() — see the creating migration's
 * docblock for why this exists (AdCampaign's own last_* columns are
 * TODAY-only and overwritten every 15 minutes, so they cannot answer a
 * "this month" question).
 */
class AdCampaignDailyMetric extends Model
{
    protected $fillable = [
        'account_id',
        'ad_campaign_id',
        'metric_date',
        'spend',
        'impressions',
        'clicks',
        'leads',
        'cpl',
    ];

    protected function casts(): array
    {
        return [
            'metric_date' => 'date',
            'spend' => 'decimal:2',
            'cpl' => 'decimal:2',
            'impressions' => 'integer',
            'clicks' => 'integer',
            'leads' => 'integer',
        ];
    }

    /** Replace cumulative daily values, even when Meta revises an earlier day. */
    public static function recordDays(AdCampaign $campaign, array $days): void
    {
        $rows = [];
        foreach ($days as $day) {
            if ($day['metric_date'] === null) {
                continue;
            }
            $leads = $day['form_leads'] ?? $day['leads'];
            if (in_array($campaign->objective, ['CLICK_TO_WHATSAPP', 'MESSAGES'], true)) {
                $leads = max($leads, $day['conversations']);
            }
            $rows[] = (new self([
                'account_id' => $campaign->account_id,
                'ad_campaign_id' => $campaign->id,
                'metric_date' => $day['metric_date'],
                'spend' => $day['spend'],
                'impressions' => $day['impressions'],
                'clicks' => $day['clicks'] ?? null,
                'leads' => $leads,
                'cpl' => $leads > 0 ? round($day['spend'] / $leads, 2) : null,
            ]))->getAttributes();
        }
        if ($rows) {
            self::query()->upsert($rows, ['ad_campaign_id', 'metric_date'], ['spend', 'impressions', 'clicks', 'leads', 'cpl']);
        }
    }

    public static function totals(int $accountId, string $from, string $to, ?array $ids = null): \Illuminate\Support\Collection
    {
        return self::forAccount($accountId)->toBase()
            ->whereBetween('metric_date', [$from, $to.' 23:59:59'])
            ->when($ids !== null, fn ($q) => $q->whereIn('ad_campaign_id', $ids))
            ->selectRaw('ad_campaign_id, SUM(spend) as spend, SUM(impressions) as impressions, SUM(clicks) as clicks, COUNT(clicks) as click_days, SUM(leads) as meta_leads, COUNT(*) as days, MAX(updated_at) as refreshed_at')
            ->groupBy('ad_campaign_id')
            ->get()->keyBy('ad_campaign_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function adCampaign(): BelongsTo
    {
        return $this->belongsTo(AdCampaign::class);
    }

    public function scopeForAccount(Builder $query, int $accountId): Builder
    {
        return $query->where('account_id', $accountId);
    }

    public function scopeBetweenDates(Builder $query, string $from, string $to): Builder
    {
        return $query->whereBetween('metric_date', [$from, $to]);
    }
}
