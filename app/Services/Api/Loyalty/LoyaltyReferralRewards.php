<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyReferralProgramme;
use App\Models\User\Workspace;
use App\Services\Documents\DocumentFormat;

/**
 * Doc 21 Phase H3a: a referral programme's rewards (21.28), in words for the
 * customers it is offered to - what the referrer, and the new customer they
 * refer, are each given once a referral qualifies (LoyaltyReferralGiving).
 */
class LoyaltyReferralRewards
{
    /** What $side is given under $programme: "A code for 10% off, at most $20.00, lasting 30 days", "100 bonus points" - or null for nothing. */
    public function words(Workspace $workspace, LoyaltyReferralProgramme $programme, string $side): ?string
    {
        if ($programme->{"{$side}_reward"} === LoyaltyReferralProgramme::REWARD_COUPON) {
            $coupon = $programme->{"{$side}Coupon"};

            if ($coupon === null) {
                return null;
            }

            $format = new DocumentFormat($workspace->date_format ?? 'd M Y', $workspace->number_format ?? 'comma_dot');
            $days   = (int) $programme->{"{$side}_valid_days"};

            return 'A code for '.lcfirst(LoyaltyCouponIssue::offer($coupon, $format, (string) $workspace->base_currency)).', lasting '.$days.' '.($days === 1 ? 'day' : 'days');
        }

        if ($programme->{"{$side}_reward"} === LoyaltyReferralProgramme::REWARD_POINTS) {
            $points = (int) $programme->{"{$side}_points"};
            $name   = mb_strtolower(trim((string) ($programme->{"{$side}Programme"}?->points_name ?: 'points')));

            return number_format($points).' bonus '.$name;
        }

        return null;
    }
}
