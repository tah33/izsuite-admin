<?php

namespace App\Jobs;

use App\Services\Api\Marketing\MarketingJourneyRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Doc 21 Phase E1: one run of a journey - its contacts entered and moved on
 * (MarketingJourneyRunner::run()). Each step is marked as it goes, so a run
 * tried again takes only what is still due.
 */
class RunMarketingJourney implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> seconds */
    public array $backoff = [60, 300];

    public function __construct(public int $journeyId) {}

    public function handle(MarketingJourneyRunner $runner): void
    {
        $runner->run($this->journeyId);
    }
}
