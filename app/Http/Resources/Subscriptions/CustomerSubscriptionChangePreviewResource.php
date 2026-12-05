<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a change of a subscription's quantities and add-ons would come to
 * (Doc 20 Phase D2b - 20.17: the customer sees the effective date and the
 * adjustment): when it takes effect, each line it changes, the days it
 * prorates and why none, each charge and credit before tax, how they are
 * billed, and what the subscription then bills each period.
 */
class CustomerSubscriptionChangePreviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $quote  = $this->resource;
        $period = $quote['period'];

        return [
            'effective'       => $quote['effective'],
            'effective_on'    => $quote['effective_on'],
            'not_prorated'    => $quote['not_prorated'],
            'lines'           => array_map(fn (array $line) => ['name' => $line['name'], 'from' => $line['from'], 'to' => $line['to']], $quote['lines']),
            'period'          => $period === null ? null : [
                'reference' => $period['reference'],
                'ends_on'   => $period['ends_on'],
                'days'      => $period['days'],
                'of_days'   => $period['of_days'],
            ],
            'adjustments'     => array_map(fn (array $row) => [
                'kind'       => $row['kind'],
                'name'       => $row['name'],
                'quantity'   => $row['quantity'],
                'unit_price' => $row['unit_price'],
                'discount'   => $row['discount'],
                'net'        => $row['net'],
            ], $quote['adjustments']),
            'charge_amount'   => $quote['charge_amount'],
            'credit_amount'   => $quote['credit_amount'],
            'charges'         => $quote['charges'],
            'next_invoice_on' => $quote['next_invoice_on'],
            'credit_invoice'  => $quote['credit'] === null ? null : $quote['credit']['invoice']->number,
            'amount'          => $quote['amount'],
            'discount_amount' => $quote['discount_amount'],
        ];
    }
}
