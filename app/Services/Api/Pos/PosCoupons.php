<?php

namespace App\Services\Api\Pos;

use App\Models\User\Contact;
use App\Models\User\LoyaltyCouponRedemption;
use App\Models\User\PosRegister;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\PosSettingRepository;
use App\Services\Api\Loyalty\LoyaltyCouponSales;
use App\Support\Decimal;

/**
 * Doc 21 Phase G2c: a cart's coupon at the Point of Sale (section 21.26).
 * Taken as the cart is priced - on its lines and totals after its own
 * discounts, as an invoice's is - it then joins the sale's discount, shared
 * over the lines before tax. The discount limits measure the sale's own
 * discounts alone. The walk-in customer is none to a coupon: one for some
 * customers, or counting each one's uses, asks for the customer first.
 * Checked again, its coupon locked, as the sale is made - which redeems it.
 */
class PosCoupons
{
    public function __construct(
        protected PosPricing $pricing,
        protected PosSettingRepository $settings,
        protected LoyaltyCouponSales $couponSales,
    ) {}

    /**
     * $lines priced as PosPricing::priced() prices them, with $discount - the
     * sale's own - and the coupon $code: the cart priced with its own
     * discounts alone ('own', what the discount limits measure); priced with
     * the coupon too, rounded to $step when one is given ('priced'); and the
     * coupon - none, why it cannot be taken, or it and what it takes off
     * ('taken', as LoyaltyCouponSales::take() gives it).
     *
     * @return array{own: array, priced: array, taken: ?array}
     */
    public function priced(Workspace $workspace, PosRegister $register, ?Contact $contact, array $lines, string $rate, string $date, ?array $discount, ?string $code, ?string $step = null): array
    {
        $own    = $this->pricing->priced($workspace, $register, $contact, $lines, $rate, $date, $discount);
        $header = ['contact_id' => $this->customerId($workspace, $contact), 'document_date' => $date, 'exchange_rate' => $rate];
        $taken  = $this->couponSales->take($workspace, $header, $own['rows'], $own['totals'], $code, LoyaltyCouponRedemption::POS);
        $off    = isset($taken['amount']) && ! Decimal::isZero($taken['amount']);

        if (! $off && $step === null) {
            return ['own' => $own, 'priced' => $own, 'taken' => $taken];
        }

        $priced = $this->pricing->priced($workspace, $register, $contact, $lines, $rate, $date, $off
            ? ['type' => 'amount', 'value' => bcadd((string) $own['totals']['discount_total'], $taken['amount'], 2)]
            : $discount, $step);

        return ['own' => $own, 'priced' => $priced, 'taken' => $taken];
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

    /** A code as a held cart keeps it: in capitals - none when empty. */
    public function code(?string $code): ?string
    {
        $code = mb_strtoupper(trim((string) $code));

        return $code === '' ? null : $code;
    }

    /** $contact as a coupon knows them: none for the walk-in customer of Settings → Point of Sale. */
    private function customerId(Workspace $workspace, ?Contact $contact): ?int
    {
        return $contact && $contact->id !== $this->settings->forWorkspace($workspace)->walk_in_contact_id ? $contact->id : null;
    }
}
