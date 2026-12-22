<?php

namespace App\Console\Commands;

use App\Services\Api\Loyalty\LoyaltyReferralSettlement;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase H3c: the referrals now due - their purchase paid in full and
 * their programme's days to wait passed, in their business's own today -
 * rewarded, held for its review or ruled out, while Loyalty is on.
 */
class SettleLoyaltyReferrals extends Command
{
    protected $signature   = 'loyalty:settle-referrals';

    protected $description = 'Reward the referrals whose purchase is paid in full and whose days to wait have passed';

    public function handle(LoyaltyReferralSettlement $settlement): int
    {
        $settled = $settlement->settleDue();

        $this->info('Settled '.$settled.' '.Str::plural('referral', $settled).'.');

        return self::SUCCESS;
    }
}
