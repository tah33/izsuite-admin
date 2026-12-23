<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyReferralProgramme;
use App\Models\User\Workspace;
use App\Services\Documents\DocumentFormat;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase H3a: a referral programme's rewards (21.28), in words for the
 * customers it is offered to, in their language - what the referrer, and the
 * new customer they refer, are each given once a referral qualifies
 * (LoyaltyReferralGiving).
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

            $offer = LoyaltyCouponIssue::offer($coupon, DocumentFormat::spoken($workspace), (string) $workspace->base_currency);
            // Within the sentence: a word's capital goes, a currency's - "USD 5.00 off" - stays.
            $offer = preg_match('/^\p{Lu}\p{Ll}/u', $offer) ? Str::lcfirst($offer) : $offer;

            return trans_choice('A code for :offer, lasting :count day|A code for :offer, lasting :count days', (int) $programme->{"{$side}_valid_days"}, ['offer' => $offer]);
        }

        if ($programme->{"{$side}_reward"} === LoyaltyReferralProgramme::REWARD_POINTS) {
            $name = mb_strtolower(trim((string) ($programme->{"{$side}Programme"}?->points_name ?: __('points'))));

            return __(':points bonus :name', ['points' => number_format((int) $programme->{"{$side}_points"}), 'name' => $name]);
        }

        return null;
    }
}
