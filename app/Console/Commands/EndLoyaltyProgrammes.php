<?php

namespace App\Console\Commands;

use App\Services\Api\Loyalty\LoyaltyProgrammeService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase F1a: active and paused loyalty programmes whose last day
 * passed - in their business's own today - ended: they issue no more points.
 */
class EndLoyaltyProgrammes extends Command
{
    protected $signature   = 'loyalty:end-programmes';

    protected $description = 'End the loyalty programmes whose last day has passed';

    public function handle(LoyaltyProgrammeService $programmes): int
    {
        $ended = $programmes->endDue();

        $this->info('Ended '.$ended.' loyalty '.Str::plural('programme', $ended).'.');

        return self::SUCCESS;
    }
}
