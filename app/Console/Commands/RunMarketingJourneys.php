<?php

namespace App\Console\Commands;

use App\Services\Api\Marketing\MarketingJourneyRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase E1: a run queued for each journey whose contacts move on -
 * the active, entering contacts on what happened since, and the completed
 * with contacts still in them (21.19).
 */
class RunMarketingJourneys extends Command
{
    protected $signature   = 'marketing:run-journeys';

    protected $description = 'Queue a run of each marketing journey whose contacts move on';

    public function handle(MarketingJourneyRunner $runner): int
    {
        $queued = $runner->dispatchAll();
        $this->info('Queued '.$queued.' '.Str::plural('journey', $queued).'.');

        return self::SUCCESS;
    }
}
