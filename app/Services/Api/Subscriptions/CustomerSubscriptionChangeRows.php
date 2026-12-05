<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\CustomerSubscriptionLine;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionChangeRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Support\Decimal;
use Closure;
use Illuminate\Support\Collection;

/**
 * The invoice rows of a subscription's changes (Doc 20 section 20.17 - Phase
 * D2b), on $period's invoice:
 *
 * - a change's own row (kind change): its charges, invoiced at once;
 * - a billing period's: the charges of changes waiting for its subscription's
 *   next invoice - added to it, or a one-time add-on taken - claimed once by
 *   the first period invoiced after them; invoiced again once voided, the
 *   same ones again.
 *
 * Each charge is a line of its own - its units at their unit price for the
 * days it covers, prorated to the cent, with the discount worked out for it -
 * taxed as its item is on the invoice's day (20.30). Credits are never an
 * invoice's lines: they are credit notes (CustomerSubscriptionChanges).
 */
class CustomerSubscriptionChangeRows
{
    public function __construct(
        protected CustomerSubscriptionChangeRepository $changes,
        protected CustomerSubscriptionRepository $subscriptions,
    ) {}

    /**
     * Inside the transaction making $period's invoice: a period's rows claim
     * the charges waiting for it, so the next invoice never bills them again.
     *
     * @return list<array<string, mixed>>
     */
    public function for(Workspace $workspace, CustomerSubscription $subscription, CustomerSubscriptionPeriod $period, Closure $taxFor): array
    {
        if (! $period->isChange() && ! $period->isPeriod()) {
            return [];
        }

        $changes = $this->changes->billedOn($period);

        if ($period->isPeriod()) {
            $waiting = $this->changes->unbilledOf($subscription);

            if ($waiting->isNotEmpty()) {
                $this->changes->markBilled($waiting->pluck('id')->all(), $period);
                $changes = $changes->concat($waiting);
            }
        }

        $charges = $changes->flatMap(fn (CustomerSubscriptionChange $change) => $change->adjustmentsOf(CustomerSubscriptionChange::CHARGE, CustomerSubscriptionChange::ONCE));

        return $charges->isEmpty() ? [] : $this->rows($workspace, $subscription, $charges, $taxFor);
    }

    /** @return list<array<string, mixed>> */
    private function rows(Workspace $workspace, CustomerSubscription $subscription, Collection $charges, Closure $taxFor): array
    {
        $lines   = $subscription->lines->concat($subscription->addons)->keyBy('id');
        $items   = $lines->pluck('item', 'item_id')->filter();
        $missing = $charges->pluck('item_id')->filter()->unique()->diff($items->keys())->values()->all();
        $items   = $missing === [] ? $items : $items->union($this->subscriptions->billedItemsFor($workspace, $missing));

        return $charges->map(function (array $charge) use ($lines, $items, $taxFor) {
            $item     = $items->get($charge['item_id']);
            $discount = (string) ($charge['discount'] ?? '0.00');
            $line     = $lines->get($charge['line_id'] ?? 0);

            return [
                'item_id'        => $charge['item_id'],
                'name'           => $charge['name'],
                'description'    => $charge['description'],
                'quantity'       => $charge['quantity'],
                'unit'           => $charge['unit'] ?? null,
                'unit_price'     => $charge['unit_price'],
                'tax_rate_id'    => $item ? $taxFor($item) : null,
                'discount_type'  => Decimal::isZero($discount) ? null : 'amount',
                'discount_value' => Decimal::isZero($discount) ? null : $discount,
                // The line it bills, while the subscription has it.
                'customer_subscription_line_id' => $line instanceof CustomerSubscriptionLine ? $line->id : null,
                'customer_subscription_charge'  => $charge['kind'] === CustomerSubscriptionChange::ONCE ? 'once' : 'change',
            ];
        })->values()->all();
    }
}
