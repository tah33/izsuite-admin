<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\CustomerPlan;
use App\Models\User\Item;
use App\Services\Api\Ecommerce\CatalogPlans;
use App\Services\Api\Ecommerce\StorefrontPricing;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A plan sold by subscription as a storefront shows it (Doc 20 Phase I4a):
 * a period's price - as $terms show prices, taxed as its product's $item -
 * how often, and whether usage is billed on top; $full, its name and its
 * one-time charges too (null for none), paid with the first period.
 *
 * @property CustomerPlan $resource
 */
class StorePlanResource extends JsonResource
{
    public function __construct(CustomerPlan $plan, private Item $item, private array $terms, private bool $full = true)
    {
        parent::__construct($plan);
    }

    public function toArray(Request $request): array
    {
        $pricing = app(StorefrontPricing::class);
        $tax     = $pricing->taxIdOf($this->item, $this->terms);
        $once    = (string) $this->one_time_amount;

        return [
            ...($this->full ? ['name' => $this->name] : []),
            'price'          => $pricing->shownPrice((string) $this->amount, $tax, $this->terms),
            // Doc 19 section 19.4: its own, whichever the visitor chose - it is sold in no other.
            'currency'       => $this->currency,
            'interval_count' => (int) $this->interval_count,
            'interval_unit'  => $this->interval_unit,
            'usage'          => app(CatalogPlans::class)->usage($this->resource),
            ...($this->full ? ['one_time' => bccomp($once, '0', 2) > 0 ? $pricing->shownPrice($once, $tax, $this->terms) : null] : []),
        ];
    }
}
