<?php

namespace App\Repositories\User;

use App\Models\User\Contact;
use App\Models\User\LoyaltyMembership;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase J5b: Loyalty's records of a contact merged into another - its
 * memberships with their ledgers and tier history, the codes and gift cards
 * made for it, the coupons it used, its referral code and its referrals.
 */
class LoyaltyMergeRepository
{
    /** The tables whose contact_id becomes the kept one's. */
    private const THEIRS = [
        'loyalty_memberships', 'loyalty_point_entries', 'loyalty_tier_changes', 'loyalty_coupons', 'loyalty_coupon_redemptions', 'loyalty_gift_cards',
    ];

    /** @return array<string, int> How many of $from's records move, by what a merge's preview calls them. */
    public function moving(Contact $from): array
    {
        $of = fn (string $table) => DB::table($table)->where('contact_id', $from->id)->count();

        return [
            'loyalty_memberships' => $of('loyalty_memberships'),
            'loyalty_coupons'     => $of('loyalty_coupons'),
            'gift_cards'          => $of('loyalty_gift_cards'),
            'referrals'           => DB::table('loyalty_referrals')->where(fn ($query) => $query->where('referrer_contact_id', $from->id)->orWhere('referred_contact_id', $from->id))->count(),
        ];
    }

    /** $from's records $to's - its referral code too, unless $to has one of its own: a contact has one. */
    public function move(Contact $from, Contact $to): void
    {
        foreach (self::THEIRS as $table) {
            DB::table($table)->where('contact_id', $from->id)->update(['contact_id' => $to->id]);
        }

        foreach (['referrer_contact_id', 'referred_contact_id'] as $side) {
            DB::table('loyalty_referrals')->where($side, $from->id)->update([$side => $to->id]);
        }

        if (DB::table('loyalty_referral_codes')->where('contact_id', $to->id)->doesntExist()) {
            DB::table('loyalty_referral_codes')->where('contact_id', $from->id)->update(['contact_id' => $to->id]);
        }
    }

    /** Membership $from merged into $to: the rewards its points were redeemed for $to's - and the memberships merged into it before, merged into $to. */
    public function follow(LoyaltyMembership $from, LoyaltyMembership $to): void
    {
        DB::table('loyalty_reward_redemptions')->where('membership_id', $from->id)->update(['membership_id' => $to->id]);
        DB::table('loyalty_memberships')->where('merged_into_id', $from->id)->update(['merged_into_id' => $to->id]);
    }
}
