<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceOrder;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyCouponRedemption;
use App\Models\User\StorefrontCustomer;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Services\Api\Loyalty\LoyaltyCouponSales;

/**
 * A loyalty coupon at the online store's checkout (Doc 21 section 21.26 -
 * Phase G2e), given in its discount code's field: a code is one across the
 * coupons and the store's discount codes, so a code none of the store's
 * discounts has may be a coupon's, while the Loyalty app is on.
 *
 * It is checked as LoyaltyCouponSales checks a coupon - at the Online Store,
 * its customer the contact of the account the shopper is signed in to, its
 * e-mail verified (none for a guest) - on the cart's products as the store
 * prices them, and taken beside the store's discounts by their stacking rule
 * (StorefrontDiscounts): at their first priority, going with others when it
 * and they all do. Free shipping takes off the shipping's price. As the order
 * is placed it is checked again, the coupon locked, and kept with the order:
 * a use from then on, given back if the order is cancelled.
 */
class StorefrontCoupons
{
    /** A coupon's place among the store's discounts, taken in order of priority: their first. */
    public const PRIORITY = 1;

    public function __construct(
        protected LoyaltyCouponSales $sales,
        protected ContactRepository $contacts,
    ) {}

    /**
     * The coupon $code is, if it is one, on the cart's $products - each with
     * its item and price, as the business keeps prices - and $shipping, the
     * shipping's price: null when no coupon has it or the Loyalty app is off,
     * else why it cannot be taken, or it and what it takes off. Locked when
     * $lock, as the order is placed.
     *
     * @param  list<array{item_id: ?int, amount: string}>  $products
     * @return null|array{coupon: ?LoyaltyCoupon, problem: ?string, off: ?string}
     */
    public function fit(Workspace $workspace, string $code, array $products, string $shipping, array $terms, string $today, ?StorefrontCustomer $account, bool $lock): ?array
    {
        $header = ['contact_id' => $this->customer($workspace, $account), 'document_date' => $today, 'exchange_rate' => $terms['rate']];
        $taken  = $this->sales->take($workspace, $header, $products, ['discount_total' => '0.00'], $code, LoyaltyCouponRedemption::STORE, $lock);

        if ($taken === null || isset($taken['none'])) {
            return null;
        }

        if (isset($taken['refused'])) {
            return ['coupon' => null, 'problem' => $this->said($taken['refused'], $account), 'off' => null];
        }

        $free = $taken['coupon']->discount_type === LoyaltyCoupon::FREE_SHIPPING;

        return ['coupon' => $taken['coupon'], 'problem' => null, 'off' => $free ? $shipping : $taken['amount']];
    }

    /**
     * The coupon among $taken - the discounts $order took as it was placed,
     * each with what it takes off - kept with the order, inside the
     * transaction that placed it: a use from now on.
     *
     * @param  list<array{discount: object, off: string}>  $taken
     */
    public function keep(EcommerceOrder $order, array $taken): void
    {
        foreach ($taken as $one) {
            if ($one['discount'] instanceof LoyaltyCoupon) {
                $this->sales->keepOrder($order, ['coupon' => $one['discount'], 'code' => $one['discount']->code, 'amount' => $one['off']]);
            }
        }
    }

    /** The contact of $account, the account the shopper is signed in to - its e-mail verified - as it stands now: none for a guest. */
    private function customer(Workspace $workspace, ?StorefrontCustomer $account): ?int
    {
        return $account?->isVerified() && $account->contact_id !== null
            ? $this->contacts->findCurrent($workspace, $account->contact_id)?->id
            : null;
    }

    /** $refused, as the shopper is told it: asked to sign in as a guest, and signed in, their e-mail not verified yet, or their account no customer of the business's. */
    private function said(string $refused, ?StorefrontCustomer $account): string
    {
        return match (true) {
            $refused !== LoyaltyCouponSales::SIGN_IN => $refused,
            $account === null                        => __('Sign in to your account to use this coupon.'),
            $account->isVerified()                   => __('This coupon is not for your account.'),
            default                                  => __("Verify your account's e-mail to use this coupon."),
        };
    }
}
