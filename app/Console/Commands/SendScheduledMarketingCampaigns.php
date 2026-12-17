<?php

namespace App\Console\Commands;

use App\Services\Api\Marketing\MarketingCampaignSending;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase C3a: scheduled campaigns whose time has come start going out
 * - or fail, with what stops them; paused while their business has
 * Marketing turned off (21.37).
 */
class SendScheduledMarketingCampaigns extends Command
{
    protected $signature   = 'marketing:send-scheduled';

    protected $description = 'Start the scheduled marketing campaigns whose time has come';

    public function handle(MarketingCampaignSending $sending): int
    {
        $started = $sending->startDue();
        $this->info('Started '.$started.' '.Str::plural('campaign', $started).'.');

        return self::SUCCESS;
    }
}
