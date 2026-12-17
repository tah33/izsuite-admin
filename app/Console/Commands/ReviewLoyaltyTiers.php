<?php

namespace App\Console\Commands;

use App\Services\Api\Loyalty\LoyaltyTierReview;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase F3a: loyalty members' tiers reviewed once a day, in their
 * business's own today - moved up to a tier they now qualify for, and down
 * from one they no longer do once its grace has passed - while Loyalty is on.
 */
class ReviewLoyaltyTiers extends Command
{
    protected $signature   = 'loyalty:review-tiers';

    protected $description = 'Move loyalty members to the tiers they qualify for, once a day';

    public function handle(LoyaltyTierReview $review): int
    {
        $moved = $review->reviewDue();

        $this->info('Moved '.$moved.' loyalty '.Str::plural('member', $moved).' to another tier.');

        return self::SUCCESS;
    }
}
