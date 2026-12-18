<?php

namespace App\Services\Api\Marketing;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyEnrolment;
use App\Models\User\MarketingJourneyStep;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyCouponRepository;
use App\Repositories\User\LoyaltyMembershipRepository;
use App\Repositories\User\MarketingJourneyEnrolmentRepository;
use App\Services\Api\Loyalty\LoyaltyCouponIssue;
use App\Services\Api\Loyalty\LoyaltyLedger;
use App\Services\Documents\DocumentFormat;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase G4c: a journey's coupon or reward (21.19). A coupon step gives
 * its contact a code of their own on the terms of one of the business's
 * coupons - what it takes off, on what, its least sale, where it is taken -
 * used once, from that day for so many days; the journey's later e-mails show
 * it after their message while it is unused and running. A reward step gives
 * bonus points to their active membership of a programme while it is active;
 * those not in it go on without. Neither while Loyalty is off.
 */
class MarketingJourneyRewards
{
    public function __construct(
        protected LoyaltyCouponIssue $issue,
        protected LoyaltyCouponRepository $coupons,
        protected LoyaltyMembershipRepository $memberships,
        protected LoyaltyLedger $ledger,
        protected MarketingJourneyEnrolmentRepository $enrolments,
    ) {}

    /** $step's code or points given to $enrolment's contact on $today - the business's day - where they can be. */
    public function give(MarketingJourney $journey, MarketingJourneyStep $step, MarketingJourneyEnrolment $enrolment, string $today): void
    {
        if (! WorkspaceApps::for($journey->workspace)->has('loyalty')) {
            return;
        }

        if ($step->offer === MarketingJourneyStep::OFFER_COUPON) {
            $terms = $step->coupon;

            if ($terms !== null && $terms->status !== LoyaltyCoupon::DISABLED) {
                $code = $this->issue->copy($journey->workspace, $enrolment->contact_id, $terms, $today, (int) $step->valid_days);
                $this->enrolments->update($enrolment, ['coupon_id' => $code->id]);
            }

            return;
        }

        $programme  = $step->programme;
        $membership = $programme?->status === LoyaltyProgramme::ACTIVE ? $this->memberships->openFor($programme, $enrolment->contact) : null;
        $current    = $membership ? $this->memberships->locked($membership) : null;

        if ($current?->status !== LoyaltyMembership::ACTIVE) {
            return;
        }

        $this->ledger->post($current, $today, [
            'type'       => LoyaltyPointEntry::ADJUSTMENT,
            'points'     => (int) $step->points,
            'expires_on' => $this->ledger->expiryFrom($today, $current->programme->expiry_months),
            'reason'     => Str::limit('Journey bonus: '.$journey->name, LoyaltyPointEntry::MAX_REASON, ''),
            'source'     => LoyaltyPointEntry::SOURCE_JOURNEY,
        ]);
    }

    /** What $enrolment's e-mail shows after its message, as HTML: the code it was given, while it is unused and running on $today - else nothing. */
    public function block(Workspace $workspace, MarketingJourneyEnrolment $enrolment, string $today): string
    {
        $code = $enrolment->coupon_id ? $this->coupons->running($workspace, $enrolment->coupon_id, $today) : null;

        if ($code === null) {
            return '';
        }

        $format   = new DocumentFormat($workspace->date_format ?? 'd M Y', $workspace->number_format ?? 'comma_dot');
        $currency = (string) $workspace->base_currency;

        return view('emails.marketing-journey-code', [
            'code'    => $code->code,
            'offer'   => $this->offer($code, $format, $currency),
            'minimum' => $code->minimum !== null ? 'on orders of '.$format->money($code->minimum, $currency).' or more' : null,
            'until'   => $code->ends_on ? $format->date($code->ends_on->toDateString()) : null,
        ])->render();
    }

    /** What code $code takes off: "10% off, at most $20.00", "$5.00 off", "Free shipping" or "One item free". */
    private function offer(LoyaltyCoupon $code, DocumentFormat $format, string $currency): string
    {
        return match ($code->discount_type) {
            LoyaltyCoupon::PERCENTAGE    => rtrim(rtrim((string) $code->discount_value, '0'), '.').'% off'.($code->max_discount !== null ? ', at most '.$format->money((string) $code->max_discount, $currency) : ''),
            LoyaltyCoupon::AMOUNT        => $format->money((string) $code->discount_value, $currency).' off',
            LoyaltyCoupon::FREE_SHIPPING => 'Free shipping',
            default                      => 'One item free',
        };
    }
}
