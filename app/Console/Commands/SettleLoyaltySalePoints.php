<?php

namespace App\Console\Commands;

use App\Services\Api\Loyalty\LoyaltySales;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase F2c: the loyalty points waiting on sales now settled - paid
 * in full and their days to return passed, in their business's own today,
 * or voided - made available, or taken back, while Loyalty is on.
 */
class SettleLoyaltySalePoints extends Command
{
    protected $signature   = 'loyalty:settle-sale-points';

    protected $description = 'Make available the loyalty points of sales paid in full whose days to return have passed';

    public function handle(LoyaltySales $sales): int
    {
        $settled = $sales->settleDue();

        $this->info('Settled the loyalty points of '.$settled.' '.Str::plural('sale', $settled).'.');

        return self::SUCCESS;
    }
}
