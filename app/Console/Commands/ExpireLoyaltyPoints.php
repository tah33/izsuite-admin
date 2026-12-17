<?php

namespace App\Console\Commands;

use App\Services\Api\Loyalty\LoyaltyPointService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase F2a: loyalty points whose day to expire has come - in their
 * business's own today - expired, lot by lot, while Loyalty is on.
 */
class ExpireLoyaltyPoints extends Command
{
    protected $signature   = 'loyalty:expire-points';

    protected $description = 'Expire the loyalty points whose day to expire has come';

    public function handle(LoyaltyPointService $points): int
    {
        $expired = $points->expireDue();

        $this->info('Expired '.$expired.' '.Str::plural('lot', $expired).' of loyalty points.');

        return self::SUCCESS;
    }
}
