<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\CatalogProduct;
use App\Models\User\CustomerPlan;

/**
 * A plan as a storefront sells it (Doc 20 Phase I4a, section 20.34). A
 * product sold By Subscription sells while Subscriptions is on ($terms'
 * plans) and its plan is still sold online (CatalogPlans::refusal) in the
 * store's currency: no rate is taken to it.
 *
 * Bought, its first payment is a period's price and its one-time charges,
 * taxed as its product's item is; the subscription its order's confirmation
 * makes bills the periods after - and its metered usage.
 */
class StorefrontPlans
{
    public function __construct(
        protected CatalogPlans $catalogPlans,
    ) {}

    /** $product's plan - loaded, with its lines - while the store sells it at $terms; else none. As the store shows it: StorePlanResource. */
    public function sold(CatalogProduct $product, array $terms): ?CustomerPlan
    {
        $plan = $product->sellsSubscription() ? $product->plan : null;

        return $plan !== null && ($terms['plans'] ?? false) && $plan->currency === $terms['currency'] && $this->catalogPlans->refusal($plan) === null
            ? $plan
            : null;
    }

    /**
     * $product's first payment as the cart sells it - a period and its
     * one-time charges, as the business keeps prices, in the store's
     * currency - shaped as StorefrontPricing::unitPrice() gives an item's:
     * its price null while it is not sold.
     *
     * @return array{price: ?string, source: string, price_list_id: null, price_list_rule_id: null}
     */
    public function price(CatalogProduct $product, array $terms): array
    {
        $plan = $this->sold($product, $terms);

        return [
            'price'              => $plan ? bcadd((string) $plan->amount, (string) $plan->one_time_amount, 2) : null,
            'source'             => StorefrontPricing::PLAN,
            'price_list_id'      => null,
            'price_list_rule_id' => null,
        ];
    }
}
