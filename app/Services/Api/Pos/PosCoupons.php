<?php

namespace App\Services\Api\Pos;

use App\Models\User\Contact;
use App\Models\User\LoyaltyCouponRedemption;
use App\Models\User\PosRegister;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\PosSettingRepository;
use App\Services\Api\Loyalty\LoyaltyCouponSales;
use App\Services\Api\Loyalty\LoyaltyPointSales;
use App\Services\Api\Loyalty\LoyaltyReferralIntake;
use App\Support\Decimal;

/**
 * Doc 21 Phase G2c: a cart's coupon at the Point of Sale (section 21.26).
 * Taken as the cart is priced - on its lines and totals after its own
 * discounts, as an invoice's is - it then joins the sale's discount, shared
 * over the lines before tax. The discount limits measure the sale's own
 * discounts alone. The walk-in customer is none to a coupon: one for some
 * customers, or counting each one's uses, asks for the customer first.
 * Checked again, its coupon locked, as the sale is made - which redeems it.
 *
 * Doc 21 Phase G3c (21.24): so are the customer's loyalty points - priced
 * after the coupon, a part of the discount too, and spent as the sale is
 * made, their member locked. The walk-in customer has none.
 *
 * Doc 21 Phase H3e (21.28): and the referral code a new customer gives, which
 * changes no price: its referral is recorded as the sale is made. The walk-in
 * customer is none to it either.
 */
class PosCoupons
{
    public function __construct(
        protected PosPricing $pricing,
        protected PosSettingRepository $settings,
        protected LoyaltyCouponSales $couponSales,
        protected LoyaltyPointSales $pointSales,
        protected LoyaltyReferralIntake $referrals,
    ) {}

    /**
     * $lines priced as PosPricing::priced() prices them, with $discount - the
     * sale's own - and the coupon $code: the cart priced with its own
     * discounts alone ('own', what the discount limits measure); priced with
     * the coupon too, rounded to $step when one is given ('priced'); and the
     * coupon - none, why it cannot be taken, or it and what it takes off
     * ('taken', as LoyaltyCouponSales::take() gives it). (Doc 21 Phase G3c)
     * Then the loyalty $points, on what it comes to with its coupon: none, why
     * they cannot be spent, or them and what they take off ('spent', as
     * LoyaltyPointSales::take() gives it).
     *
     * @return array{own: array, priced: array, taken: ?array, spent: ?array}
     */
    public function priced(Workspace $workspace, PosRegister $register, ?Contact $contact, array $lines, string $rate, string $date, ?array $discount, ?string $code, ?string $step = null, ?int $points = null): array
    {
        $own    = $this->pricing->priced($workspace, $register, $contact, $lines, $rate, $date, $discount);
        $header = ['contact_id' => $this->customerId($workspace, $contact), 'document_date' => $date, 'exchange_rate' => $rate, 'location_id' => $register->location_id];
        $taken  = $this->couponSales->take($workspace, $header, $own['rows'], $own['totals'], $code, LoyaltyCouponRedemption::POS);
        $coupon = isset($taken['amount']) && ! Decimal::isZero($taken['amount']) ? $taken['amount'] : '0.00';
        $before = $points && ! Decimal::isZero($coupon) ? $this->pricing->priced($workspace, $register, $contact, $lines, $rate, $date, $this->withOff($own, $coupon)) : $own;
        $spent  = $this->pointSales->take($workspace, $header, $before['rows'], $before['totals'], $points, 'pos');
        $off    = bcadd($coupon, $spent['amount'] ?? '0.00', 2);

        if (Decimal::isZero($off) && $step === null) {
            return ['own' => $own, 'priced' => $own, 'taken' => $taken, 'spent' => $spent];
        }

        $priced = $this->pricing->priced($workspace, $register, $contact, $lines, $rate, $date, Decimal::isZero($off) ? $discount : $this->withOff($own, $off), $step);

        return ['own' => $own, 'priced' => $priced, 'taken' => $taken, 'spent' => $spent];
    }

    /** Doc 21 Phase G3c: the points $spent (priced()'s) as the cart shows them: how many and what they take off - or none. */
    public function shownPoints(?array $spent): ?array
    {
        return isset($spent['amount']) ? ['points' => $spent['points'], 'amount' => $spent['amount']] : null;
    }

    /** Doc 21 Phase G3c: $spent refused at the cart's points field. */
    public function refusePointsIf(?array $spent): void
    {
        $this->pointSales->refuseIf($spent);
    }

    /** Doc 21 Phase G3c: the points $contact may spend at $register - none for the walk-in customer. */
    public function available(Workspace $workspace, ?Contact $contact, PosRegister $register): ?array
    {
        return $this->pointSales->available($workspace, $this->customerId($workspace, $contact), $register->location_id, 'pos');
    }

    /** Doc 21 Phase G3c: the points $invoice holds - the sale just made - spent in its transaction, their member locked. */
    public function spend(Workspace $workspace, SalesDocument $invoice): void
    {
        $this->pointSales->redeem($workspace, $invoice, 'pos');
    }

    /** Doc 21 Phase G3c: points as a cart gives or keeps them - none for nothing. */
    public function points(mixed $points): ?int
    {
        return is_numeric($points) && (int) $points > 0 ? (int) $points : null;
    }

    /** The coupon $taken (priced()'s) as the cart shows it: its code and what it takes off - or none. */
    public function shown(?array $taken): ?array
    {
        return isset($taken['coupon']) ? ['code' => $taken['code'], 'amount' => $taken['amount']] : null;
    }

    /** $taken refused at the cart's coupon field. */
    public function refuseIf(?array $taken): void
    {
        $this->couponSales->refuseIf($taken);
    }

    /** The coupon $taken, if any, redeemed on $invoice - the sale just made to $contact - in its transaction. */
    public function redeem(Workspace $workspace, SalesDocument $invoice, ?array $taken, Contact $contact): void
    {
        if (isset($taken['coupon'])) {
            $this->couponSales->redeemAt($workspace, $invoice, $taken, LoyaltyCouponRedemption::POS, $this->customerId($workspace, $contact));
        }
    }

    /** Doc 21 Phase H3e: referral code $code of a cart of $contact's, as the till shows it (LoyaltyReferralIntake::review()). */
    public function referral(Workspace $workspace, string $today, ?string $code, ?Contact $contact): array
    {
        return $this->referrals->review($workspace, $today, $code, $this->customerId($workspace, $contact));
    }

    /** Doc 21 Phase H3e: $code as the sale to $contact takes it - refused at the cart's field when it does not. */
    public function referralTaken(Workspace $workspace, string $today, ?string $code, Contact $contact): ?string
    {
        return $this->referrals->kept($workspace, $today, $code, $this->customerId($workspace, $contact));
    }

    /** Doc 21 Phase H3e: the referral of $invoice, the sale just made to $contact with code $code, if any, in its transaction. */
    public function refer(Workspace $workspace, SalesDocument $invoice, ?string $code, Contact $contact): void
    {
        $this->referrals->sold($workspace, $invoice, $code, LoyaltyReferralIntake::POS, $this->customerId($workspace, $contact));
    }

    /** A code as a held cart keeps it: in capitals - none when empty. */
    public function code(?string $code): ?string
    {
        $code = mb_strtoupper(trim((string) $code));

        return $code === '' ? null : $code;
    }

    /** $priced's discount, with $off more taken off it: an amount. */
    private function withOff(array $priced, string $off): array
    {
        return ['type' => 'amount', 'value' => bcadd((string) $priced['totals']['discount_total'], $off, 2)];
    }

    /** $contact as a coupon knows them: none for the walk-in customer of Settings → Point of Sale. */
    private function customerId(Workspace $workspace, ?Contact $contact): ?int
    {
        return $contact && $contact->id !== $this->settings->forWorkspace($workspace)->walk_in_contact_id ? $contact->id : null;
    }
}
