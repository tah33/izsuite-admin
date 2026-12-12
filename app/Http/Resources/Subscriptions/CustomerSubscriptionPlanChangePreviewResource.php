<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What moving a subscription to another plan would come to (Doc 20 Phase
 * E3a - 20.18: the previous plan, the new plan, the effective date and the
 * proration): when it takes effect, the plans it leaves and takes, whether it
 * then bills more or less each period, the days it prorates and why none,
 * the old plan's credit - an estimate where it is worked out as it takes
 * effect, or why there is none - the new plan's charges, and how they are
 * billed.
 *
 * Phase E3b: to a plan billed at another interval or timing, how it bills
 * it and the new plan's first billing period - its billing begun again.
 */
class CustomerSubscriptionPlanChangePreviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $quote  = $this->resource;
        $period = $quote['period'];
        $plan   = fn (array $plan) => ['name' => $plan['name'], 'version' => $plan['version']];

        return [
            'effective'        => $quote['effective'],
            'effective_on'     => $quote['effective_on'],
            'not_prorated'     => $quote['not_prorated'],
            'from_plan'        => $plan($quote['from_plan']),
            'to_plan'          => $plan($quote['to_plan']),
            'direction'        => $quote['direction'],
            'from_amount'      => $quote['from_amount'],
            'amount'           => $quote['amount'],
            'discount_amount'  => $quote['discount_amount'],
            // Phase E3b: none while billed as it is.
            'to_billing'       => $quote['billed_otherwise'] ? $quote['to_billing'] : null,
            'first_period'     => $quote['first_period'],
            'period'           => $period === null ? null : [
                'reference' => $period['reference'],
                'ends_on'   => $period['ends_on'],
                'days'      => $period['days'],
                'of_days'   => $period['of_days'],
            ],
            'adjustments'      => array_map(fn (array $row) => [
                'kind'       => $row['kind'],
                'name'       => $row['name'],
                'quantity'   => $row['quantity'],
                'unit_price' => $row['unit_price'],
                'discount'   => $row['discount'],
                'net'        => $row['net'],
            ], $quote['adjustments']),
            'charge_amount'    => $quote['charge_amount'],
            'charges'          => $quote['charges'],
            'next_invoice_on'  => $quote['next_invoice_on'],
            'credit_amount'    => $quote['credit_amount'],
            'credit_estimated' => $quote['credit_estimated'],
            'credit_invoice'   => $quote['credit'] === null ? null : $quote['credit']['invoice']->number,
            'credit_why'       => $quote['credit_why'],
        ];
    }
}
