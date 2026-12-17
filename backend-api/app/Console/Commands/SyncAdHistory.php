<?php

namespace App\Console\Commands;

use App\Models\AdCampaign;
use App\Services\Ads\MetaCampaignHistory;
use Illuminate\Console\Command;

class SyncAdHistory extends Command
{
    protected $signature = 'ads:sync-history';
    protected $description = 'Refresh daily Meta reports for active and recently paused campaigns';

    public function handle(MetaCampaignHistory $history): int
    {
        $today = now()->startOfDay();
        $from = $today->copy()->subDays(30);
        $days = $failed = 0;
        $campaigns = $history->campaigns()->where(fn ($q) => $q
            ->where('status', AdCampaign::STATUS_ACTIVE)
            ->orWhere('updated_at', '>=', $from));

        foreach ($campaigns->lazyById(50) as $campaign) {
            $count = $history->sync($campaign, $from->toDateString(), $today->toDateString());
            if ($count === null) {
                $failed++;
                $this->warn("Could not refresh campaign #{$campaign->id}.");
            } else {
                $days += $count;
            }
        }
        $this->info("Updated {$days} daily snapshots. Failed campaigns: {$failed}.");
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
