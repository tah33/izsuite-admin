<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\Contact;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\LoyaltyReferral;
use App\Models\User\LoyaltyReferralProgramme;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyMembershipRepository;
use App\Repositories\User\LoyaltyProgrammeRepository;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase H3c: a referral's rewards given (21.28) - to the referrer,
 * and to the new customer they referred, each as its programme says now: a
 * code of their own on the terms of its coupon, used once, from that day for
 * so many days; or bonus points in its loyalty programme, which they join if
 * they are not a member yet. What stands in a side's way is said, so the
 * referral is held for the business to put right. One whose contact was
 * merged into another is given theirs as the contact kept.
 */
class LoyaltyReferralGiving
{
    public function __construct(
        protected LoyaltyCouponIssue $coupons,
        protected LoyaltyProgrammeRepository $programmes,
        protected LoyaltyMembershipRepository $memberships,
        protected LoyaltyEnrolment $enrolment,
        protected LoyaltyLedger $ledger,
    ) {}

    /** Whether $side of $referral is given anything under its programme. */
    public function gives(LoyaltyReferral $referral, string $side): bool
    {
        return $referral->programme->{"{$side}_reward"} !== LoyaltyReferralProgramme::REWARD_NONE;
    }

    /** What stands in the way of $side of $referral being given its reward on $today, in words - null when nothing does. */
    public function obstacle(Workspace $workspace, LoyaltyReferral $referral, string $side, string $today): ?string
    {
        if (! $this->gives($referral, $side)) {
            return null;
        }

        $contact = $this->contactOf($referral, $side);

        if ($contact === null) {
            return ($side === 'referrer' ? 'The referrer' : 'The new customer').' is no longer one of your contacts.';
        }

        if (! $contact->is_active) {
            return "{$contact->name} is deactivated.";
        }

        return $referral->programme->{"{$side}_reward"} === LoyaltyReferralProgramme::REWARD_COUPON
            ? $this->couponObstacle($referral->programme->{"{$side}Coupon"})
            : $this->pointsObstacle($workspace, $referral->programme->{"{$side}Programme"}, $contact, $today);
    }

    /**
     * $side of $referral, with nothing in its way, given its reward on $today
     * inside the caller's transaction: what is kept on the referral.
     *
     * @return array<string, int|null>
     */
    public function give(Workspace $workspace, LoyaltyReferral $referral, string $side, string $today): array
    {
        $programme = $referral->programme;
        $contact   = $this->contactOf($referral, $side);

        if ($programme->{"{$side}_reward"} === LoyaltyReferralProgramme::REWARD_COUPON) {
            $code = $this->coupons->copy($workspace, $contact->id, $programme->{"{$side}Coupon"}, $today, (int) $programme->{"{$side}_valid_days"});

            return ["{$side}_coupon_id" => $code->id];
        }

        // Held, as joining it is: one membership of it at a time that is not closed.
        $in         = $this->programmes->locked($programme->{"{$side}Programme"});
        $open       = $this->memberships->openFor($in, $contact);
        $membership = $this->memberships->locked($open ?? $this->enrolment->join($workspace, $in, $contact, $today, null, LoyaltyPointEntry::SOURCE_REFERRAL));

        $entry = $this->ledger->post($membership, $today, [
            'type'       => LoyaltyPointEntry::ADJUSTMENT,
            'points'     => (int) $programme->{"{$side}_points"},
            'expires_on' => $this->ledger->expiryFrom($today, $in->expiry_months),
            'reason'     => Str::limit(($side === 'referrer' ? 'For referring a friend: ' : 'For coming by a friend\'s referral: ').$programme->name, LoyaltyPointEntry::MAX_REASON, ''),
            'source'     => LoyaltyPointEntry::SOURCE_REFERRAL,
        ]);

        return ["{$side}_entry_id" => $entry->id];
    }

    /** $side's contact of $referral: the one kept, where it was merged into another. */
    public function contactOf(LoyaltyReferral $referral, string $side): ?Contact
    {
        $contact = $referral->{$side};

        for ($merges = 0; $contact?->merged_into_id !== null && $merges < 10; $merges++) {
            $contact = $contact->mergedInto;
        }

        return $contact;
    }

    private function couponObstacle(?LoyaltyCoupon $terms): ?string
    {
        return match (true) {
            $terms === null                            => 'The coupon whose terms its code has is no longer there.',
            $terms->status === LoyaltyCoupon::DISABLED => "Coupon {$terms->name} ({$terms->code}), whose terms its code has, is disabled.",
            default                                    => null,
        };
    }

    private function pointsObstacle(Workspace $workspace, ?LoyaltyProgramme $programme, Contact $contact, string $today): ?string
    {
        if ($programme === null) {
            return 'The loyalty programme its points are in is no longer there.';
        }

        if (! $programme->issuesOn($today)) {
            return "{$programme->name} gives no points now: it is ".($programme->status === LoyaltyProgramme::ACTIVE ? 'active, but not on this day' : LoyaltyProgramme::STATUS_NAMES[$programme->status]).'.';
        }

        $membership = $this->memberships->openFor($programme, $contact);

        return match (true) {
            $membership === null                                 => $this->enrolment->refusal($workspace, $programme, $contact),
            $membership->status !== LoyaltyMembership::ACTIVE    => "{$contact->name}'s membership of {$programme->name}, {$membership->number}, is suspended.",
            default                                              => null,
        };
    }
}
