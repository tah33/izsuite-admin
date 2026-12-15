<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\CatalogProduct;
use App\Models\User\CustomerPlan;
use App\Models\User\Item;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerPlanRepository;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Plans sold in the store (Doc 20 Phase I4a, section 20.34): a catalog
 * product sold By Subscription sells one of the business's plans, bought at
 * checkout - its first period paid with the order, the rest billed by the
 * subscription the order's confirmation makes.
 *
 * A plan sells online while it is active, billed in advance - paid for as it
 * is bought - and without a trial, which checkout could not take. Its
 * product is a service item - nothing to deliver - without options. While
 * Subscriptions is off a product is not newly sold so; one sold so already
 * keeps its plan.
 */
class CatalogPlans
{
    public function __construct(
        protected CustomerPlanRepository $plans,
    ) {}

    /**
     * The plans a product's form offers - each sold online, and its own
     * whatever it is now - each with its lines (CatalogEntryResource shows
     * what each comes to). None while Subscriptions is off and the product
     * sells none.
     */
    public function options(Workspace $workspace, ?CatalogProduct $product): ?Collection
    {
        $own = $product?->sellsSubscription() ? $product->customer_plan_id : null;

        if ($own === null && ! WorkspaceApps::for($workspace)->has('subscriptions')) {
            return null;
        }

        return $this->plans->sellableOnline($workspace, $own);
    }

    /**
     * The plan a product sold By Subscription sells, checked - null for any
     * other way of selling. $data is validated (see SaveCatalogProductRequest).
     */
    public function check(Workspace $workspace, Item $item, ?CatalogProduct $product, array $data): ?int
    {
        if ($data['sales_method'] !== CatalogProduct::SUBSCRIPTION) {
            return null;
        }

        $id   = (int) ($data['customer_plan_id'] ?? 0);
        $plan = $id ? $this->plans->findFor($workspace, $id) : null;
        $kept = $product?->sellsSubscription() && $product->customer_plan_id === $plan?->id;

        $refusal = match (true) {
            ! $kept && ! WorkspaceApps::for($workspace)->has('subscriptions') => ['sales_method', 'Turn on Subscriptions to sell a plan online.'],
            $plan === null                                                    => ['customer_plan_id', 'Choose the plan it sells.'],
            $item->type !== Item::TYPE_SERVICE                                => ['sales_method', 'A plan is sold on a service item - nothing is delivered. Choose another way to sell this one.'],
            (bool) $product?->variants->isNotEmpty()                          => ['sales_method', 'A product with options is sold at a price. Remove its options to sell a plan.'],
            ! $kept && $this->refusal($plan) !== null                         => ['customer_plan_id', $this->refusal($plan)],
            default                                                           => null,
        };

        if ($refusal !== null) {
            throw ValidationException::withMessages([$refusal[0] => $refusal[1]]);
        }

        return $plan->id;
    }

    /** Why $plan is not sold online now - null: it is. */
    public function refusal(CustomerPlan $plan): ?string
    {
        return match (true) {
            $plan->status !== CustomerPlan::ACTIVE  => "{$plan->name} is not active: only an active plan is sold online.",
            $plan->timing !== CustomerPlan::IN_ADVANCE => "{$plan->name} is billed in arrears: a plan sold online is paid for as it is bought.",
            (int) $plan->trial_days > 0             => "{$plan->name} starts with a trial, which checkout cannot take: sell a plan without one.",
            default                                 => null,
        };
    }

    /** Whether $plan bills metered usage on top of its price (its lines loaded). */
    public function usage(CustomerPlan $plan): bool
    {
        return $plan->lines->contains('billing_model', CustomerPlan::METERED);
    }
}
