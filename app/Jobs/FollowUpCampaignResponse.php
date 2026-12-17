<?php

namespace App\Jobs;

use App\Services\Api\Marketing\MarketingCampaignResponses;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A campaign recipient's response - a click on $url, at $at - followed up in
 * CRM (Doc 21 Phase D3a): see MarketingCampaignResponses. Made once in its
 * transaction, so a try again makes nothing twice.
 */
class FollowUpCampaignResponse implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> seconds */
    public array $backoff = [60, 300];

    public function __construct(public int $messageId, public string $url, public string $at) {}

    public function handle(MarketingCampaignResponses $responses): void
    {
        $responses->followUp($this->messageId, $this->url, CarbonImmutable::parse($this->at));
    }
}
