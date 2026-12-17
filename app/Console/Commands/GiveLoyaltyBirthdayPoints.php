<?php

namespace App\Console\Commands;

use App\Services\Api\Loyalty\LoyaltyPointService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase F2a: the birthday points of programmes with a birthday rule,
 * given once a year to each active member in their birthday month - in
 * their business's own today - while Loyalty is on.
 */
class GiveLoyaltyBirthdayPoints extends Command
{
    protected $signature   = 'loyalty:birthday-points';

    protected $description = 'Give loyalty members their birthday points, once a year in their birthday month';

    public function handle(LoyaltyPointService $points): int
    {
        $given = $points->giveBirthdayPoints();

        $this->info('Gave birthday points to '.$given.' loyalty '.Str::plural('member', $given).'.');

        return self::SUCCESS;
    }
}
