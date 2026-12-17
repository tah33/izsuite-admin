<?php

namespace App\Jobs;

use App\Services\Api\Marketing\MarketingCampaignSending;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Doc 21 Phase C3a: the next batch of a campaign's messages sent - then the
 * next batch's job, until none is left (MarketingCampaignSending::deliver()).
 * Each message is marked as it goes, so a run tried again sends only what
 * is still Queued.
 */
class SendMarketingCampaign implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> seconds */
    public array $backoff = [60, 300];

    public function __construct(public int $campaignId) {}

    public function handle(MarketingCampaignSending $sending): void
    {
        $sending->deliver($this->campaignId);
    }
}
