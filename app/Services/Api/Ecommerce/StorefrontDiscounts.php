<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceDiscount;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\StorefrontCustomer;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\EcommerceDiscountRepository;
use App\Services\Documents\DocumentFormat;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * The discounts an order takes at checkout (Doc 19 section 19.31 - Phases H1
 * to H2b), worked out by the backend at each quote and again as the order is
 * placed: the code the customer gives, and the business's automatic
 * discounts - each checked by its rules:
 *
 * - its business's, active, within its days (where the business is);
 * - (Phase H2b) whom it is for: everyone, those signed in to their account,
 *   or chosen contacts signed in to theirs, its e-mail verified;
 * - the order's products meeting its minimum (in the base currency, as the
 *   shipping rates weigh them);
 * - uses left in all and by the customer's e-mail;
 * - products in the cart it is for: any, chosen ones, or (Phase H2b) those
 *   of chosen categories - a product in one by its listing's item.
 *
 * A code that fails says why; an automatic discount that fails is simply not
 * taken. Each takes off, as the business keeps prices in the store's
 * currency, a percentage of the products it is for, its amount (no more than
 * they come to) or the shipping's price.
 *
 * They are taken in order of priority - at the same priority, the one taking
 * off more first. The first is taken; each after it only when it and every
 * one taken so far go with others, so a code left out says so. One that takes
 * nothing off keeps none out. Each takes off its own share of the prices as
 * they are; together never more than the products come to (an order's
 * discount, Phase F5b), nor the shipping twice.
 *
 * A code none of them has may be a loyalty coupon's (Doc 21 Phase G2e -
 * StorefrontCoupons), checked by its own rules and taken beside them by the
 * same rule, at their first priority.
 */
class StorefrontDiscounts
{
    public function __construct(
        protected EcommerceDiscountRepository $discounts,
        protected StorefrontPricing $pricing,
        protected ContactRepository $contacts,
        protected StorefrontCoupons $coupons,
    ) {}

    /**
     * What $code and the automatic discounts take off the cart: $rows its
     * products then its shipping, $read StorefrontCartLines' (the products'
     * listings), $parcel what the shipping rates weigh; $email the customer's,
     * and (Phase H2b) $account the one they are signed in to, if they are.
     * Locked when $lock - as the order is placed, inside its transaction - so
     * their uses are counted once. (Doc 21 Phase G2e) $code may be a loyalty
     * coupon's.
     *
     * @return array{
     *     code: array{discount: EcommerceDiscount|LoyaltyCoupon|null, code: string, problem: ?string}|null,
     *     taken: list<array{discount: EcommerceDiscount|LoyaltyCoupon, off: string}>,
     *     off: ?string
     * }
     */
    public function take(Workspace $workspace, ?string $code, array $rows, array $read, array $terms, array $parcel, string $today, ?string $email, ?StorefrontCustomer $account = null, bool $lock = false): array
    {
        $code      = mb_strtoupper(trim((string) $code));
        $given     = $code === '' ? null : $this->discounts->findByCode($workspace, $code, $lock);
        $automatic = $this->discounts->automaticFor($workspace, $today, $lock);
        $uses      = $this->discounts->usesOf(array_values(array_filter([...$automatic->pluck('id')->all(), $given?->id])), $email, $lock);
        $who       = $this->who($workspace, $account, $automatic->concat(array_filter([$given])));
        $cart      = $this->cart($rows, $read);
        $format    = DocumentFormat::spoken($workspace);
        $check     = fn (EcommerceDiscount $discount) => $this->fit($discount, $cart, $terms, $parcel, $today, $email, $who, $uses[$discount->id] ?? ['all' => 0, 'customer' => 0], $format);
        $problem   = null;
        $fits      = [];

        if ($code !== '') {
            // Doc 21 Phase G2e: a code none of the store's discounts has may be a loyalty coupon's.
            $coupon  = $given ? null : $this->coupons->fit($workspace, $code, $this->sold($rows), $cart['shipping'], $terms, $today, $account, $lock);
            $fit     = $coupon ?? ($given ? $check($given) : ['problem' => __('This discount code is not valid.'), 'off' => null]);
            $given ??= $coupon['coupon'] ?? null;
            $problem = $fit['problem'];

            if ($problem === null && bccomp($fit['off'], '0', 2) > 0) {
                $fits[] = ['discount' => $given, 'off' => $fit['off']];
            }
        }

        foreach ($automatic as $discount) {
            $fit = $check($discount);

            if ($fit['problem'] === null && bccomp($fit['off'], '0', 2) > 0) {
                $fits[] = ['discount' => $discount, 'off' => $fit['off']];
            }
        }

        ['taken' => $taken, 'blocker' => $blocker] = $this->together($fits, $given);

        if ($blocker !== null) {
            $problem = __('This code does not go with :name, already on your order.', ['name' => $blocker->name]);
        }

        $taken = $this->capped($taken, $cart);

        return [
            'code'  => $code === '' ? null : ['discount' => $given, 'code' => $code, 'problem' => $problem],
            'taken' => $taken,
            'off'   => $taken === [] ? null : Decimal::sum(array_column($taken, 'off')),
        ];
    }

    /**
     * Whether $discount fits the cart - else why not, as a code says it - and
     * what it takes off by itself: never more than the products come to.
     *
     * @param  array{signed_in: bool, verified: bool, contact: ?int}  $who
     * @param  array{all: int, customer: int}  $uses
     * @return array{problem: ?string, off: ?string}
     */
    private function fit(EcommerceDiscount $discount, array $cart, array $terms, array $parcel, string $today, ?string $email, array $who, array $uses, DocumentFormat $format): array
    {
        $refuse = fn (string $problem) => ['problem' => $problem, 'off' => null];

        if (! $discount->is_active) {
            return $refuse(__('This discount code is not valid.'));
        }

        if ($discount->starts_on !== null && $discount->starts_on->toDateString() > $today) {
            return $refuse(__('This code works from :date.', ['date' => $format->date($discount->starts_on->toDateString())]));
        }

        if ($discount->ends_on !== null && $discount->ends_on->toDateString() < $today) {
            return $refuse(__('This code ended on :date.', ['date' => $format->date($discount->ends_on->toDateString())]));
        }

        // Phase H2b: whom it is for - those signed in to their account, or chosen contacts signed in to theirs, its e-mail verified.
        if ($discount->customers !== EcommerceDiscount::EVERYONE && ! $who['signed_in']) {
            return $refuse(__('Sign in to your account to use this code.'));
        }

        if ($discount->customers === EcommerceDiscount::CONTACTS && ! $who['verified']) {
            return $refuse(__("Verify your account's e-mail to use this code."));
        }

        if ($discount->customers === EcommerceDiscount::CONTACTS && ! in_array($who['contact'], $discount->contacts->pluck('id')->all(), true)) {
            return $refuse(__('This code is not for your account.'));
        }

        if ($discount->minimum !== null && bccomp($parcel['subtotal'], (string) $discount->minimum, 2) < 0) {
            return $refuse(__('This code is for orders of :amount or more.', ['amount' => $format->money($this->pricing->inCurrency((string) $discount->minimum, $terms), $terms['currency'])]));
        }

        if ($discount->usage_limit !== null && $uses['all'] >= $discount->usage_limit) {
            return $refuse(__('This code has been used as often as it may be.'));
        }

        if ($email && $discount->per_customer_limit !== null && $uses['customer'] >= $discount->per_customer_limit) {
            return $refuse(__('You have used this code as often as it may be.'));
        }

        // The products it is for: any, the listings chosen, or (Phase H2b) those in the categories chosen.
        $eligible = match ($discount->applies_to) {
            EcommerceDiscount::PRODUCTS   => $this->among($cart['products'], 'listing', $discount->products->pluck('id')->all()),
            EcommerceDiscount::CATEGORIES => $this->among($cart['products'], 'category', $discount->categories->pluck('id')->all()),
            default                       => $cart['products'],
        };

        if ($eligible === []) {
            return $refuse($cart['gift_cards'] && $cart['products'] === [] ? __('Discount codes take nothing off gift cards.') : __('This code is for products not in your cart.'));
        }

        $base = Decimal::sum(array_column($eligible, 'base'));
        $off  = match ($discount->kind) {
            EcommerceDiscount::PERCENTAGE => Decimal::round(bcdiv(bcmul($base, (string) $discount->value, 10), '100', 10)),
            EcommerceDiscount::AMOUNT     => Decimal::min($this->pricing->inCurrency((string) $discount->value, $terms), $base),
            default                       => $cart['shipping'],
        };

        return ['problem' => null, 'off' => Decimal::min($off, $cart['all'])];
    }

    /**
     * $fits taken in order of priority - at the same priority the one taking
     * off more first, then the older: the first, and each after it while it
     * and every one taken go with others. The code given ($given), left out,
     * with the discount it does not go with.
     *
     * @param  list<array{discount: EcommerceDiscount|LoyaltyCoupon, off: string}>  $fits
     * @return array{taken: list<array{discount: EcommerceDiscount|LoyaltyCoupon, off: string}>, blocker: ?EcommerceDiscount}
     */
    private function together(array $fits, EcommerceDiscount|LoyaltyCoupon|null $given): array
    {
        usort($fits, fn (array $a, array $b) => ($this->priority($a['discount']) <=> $this->priority($b['discount']))
            ?: bccomp($b['off'], $a['off'], 2)
            ?: ($a['discount']->id <=> $b['discount']->id));

        $taken   = [];
        $blocker = null;

        foreach ($fits as $fit) {
            $goes = $taken === [] || ($fit['discount']->combines && array_reduce($taken, fn (bool $all, array $one) => $all && $one['discount']->combines, true));

            if ($goes) {
                $taken[] = $fit;
            } elseif ($given !== null && $fit['discount']->is($given)) {
                $blocker = (collect($taken)->first(fn (array $one) => ! $one['discount']->combines) ?? $taken[0])['discount'];
            }
        }

        return ['taken' => $taken, 'blocker' => $blocker];
    }

    /**
     * $taken, each taking off no more than is left of the products - and,
     * for free shipping, of the shipping - in the order taken; those left
     * with nothing to take off dropped.
     *
     * @param  list<array{discount: EcommerceDiscount|LoyaltyCoupon, off: string}>  $taken
     * @return list<array{discount: EcommerceDiscount|LoyaltyCoupon, off: string}>
     */
    private function capped(array $taken, array $cart): array
    {
        $products = $cart['all'];
        $shipping = $cart['shipping'];

        foreach ($taken as $at => $one) {
            $off = $one['off'];

            if ($this->freeShipping($one['discount'])) {
                $off      = Decimal::min($off, $shipping);
                $shipping = bcsub($shipping, $off, 2);
            }

            $off      = Decimal::min($off, $products);
            $products = bcsub($products, $off, 2);

            $taken[$at]['off'] = $off;
        }

        return array_values(array_filter($taken, fn (array $one) => bccomp($one['off'], '0', 2) > 0));
    }

    /**
     * The cart as discounts weigh it: each product row's listing, (Phase H2b)
     * its category - its listing's item's, as the store's category pages list
     * it - and its price by its quantity, as the business keeps prices, to the
     * cent; what the products come to, and the shipping's. (Doc 21 Phase H2j)
     * Its gift cards left out - what one is sold for is what it is worth -
     * and whether it has any.
     *
     * @return array{products: list<array{listing: ?int, category: ?int, base: string}>, gift_cards: bool, all: string, shipping: string}
     */
    private function cart(array $rows, array $read): array
    {
        $listings = array_values(array_filter($read['lines'], fn (array $line) => $line['problem'] === null));
        $products = array_values(array_filter($rows, fn (array $row) => ($row['kind'] ?? 'product') !== 'shipping'));
        $shipped  = array_filter($rows, fn (array $row) => ($row['kind'] ?? 'product') === 'shipping');
        $weighed  = array_map(fn (array $row, int $at) => [
            'listing'  => $listings[$at]['product']->id ?? null,
            'category' => ($listings[$at]['product'] ?? null)?->item?->category_id,
            'base'     => $this->base($row),
        ], $products, array_keys($products));
        $priced   = array_values(array_filter($weighed, fn (array $product, int $at) => empty($products[$at]['gift_card']), ARRAY_FILTER_USE_BOTH));

        return [
            'products'   => $priced,
            'gift_cards' => count($priced) < count($weighed),
            'all'        => Decimal::sum(array_column($priced, 'base')),
            'shipping'   => Decimal::sum(array_map(fn (array $row) => $this->base($row), $shipped)),
        ];
    }

    /**
     * Of the cart's $products, those whose $by - listing or category - is
     * among $ids.
     *
     * @return list<array{listing: ?int, category: ?int, base: string}>
     */
    private function among(array $products, string $by, array $ids): array
    {
        return array_values(array_filter($products, fn (array $product) => in_array($product[$by], $ids, true)));
    }

    /**
     * Phase H2b: who is checking out, as the discounts weigh it: whether they
     * are signed in to their account, its e-mail verified, and - read only when
     * one of $discounts is for chosen contacts - the contact it is linked to,
     * as it stands after any merge (none once inactive).
     *
     * @param  Collection<int, EcommerceDiscount>  $discounts
     * @return array{signed_in: bool, verified: bool, contact: ?int}
     */
    private function who(Workspace $workspace, ?StorefrontCustomer $account, Collection $discounts): array
    {
        $verified = (bool) $account?->isVerified();
        $needed   = $verified && $account->contact_id !== null
            && $discounts->contains(fn (EcommerceDiscount $discount) => $discount->customers === EcommerceDiscount::CONTACTS);

        return [
            'signed_in' => $account !== null,
            'verified'  => $verified,
            'contact'   => $needed ? $this->contacts->findCurrent($workspace, $account->contact_id)?->id : null,
        ];
    }

    /** Doc 21 Phase G2e: the cart's products as a coupon weighs them - each with its item and price, as the business keeps prices, and (Phase H2j) whether it is a gift card. */
    private function sold(array $rows): array
    {
        $products = array_filter($rows, fn (array $row) => ($row['kind'] ?? 'product') !== 'shipping');

        return array_values(array_map(fn (array $row) => ['item_id' => $row['item_id'] ?? null, 'quantity' => $row['quantity'] ?? 1, 'amount' => $this->base($row), 'gift_card' => ! empty($row['gift_card'])], $products));
    }

    /** Where $discount stands in the order of priority: a loyalty coupon at the store's first (Doc 21 Phase G2e). */
    private function priority(EcommerceDiscount|LoyaltyCoupon $discount): int
    {
        return $discount instanceof LoyaltyCoupon ? StorefrontCoupons::PRIORITY : (int) $discount->priority;
    }

    /** Whether $discount takes off the shipping - a loyalty coupon by its discount's type (Doc 21 Phase G2e). */
    private function freeShipping(EcommerceDiscount|LoyaltyCoupon $discount): bool
    {
        return ($discount instanceof LoyaltyCoupon ? $discount->discount_type : $discount->kind) === EcommerceDiscount::FREE_SHIPPING;
    }

    /** A row's quantity by its price, to the cent, as the business keeps prices - as SalesCalculator works it out. */
    private function base(array $row): string
    {
        return Decimal::round(bcmul((string) $row['quantity'], (string) $row['unit_price'], 10));
    }
}
