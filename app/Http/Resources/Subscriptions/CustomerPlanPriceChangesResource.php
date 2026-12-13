<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A plan's subscriptions on an earlier version (Doc 20 Phase E4a - 20.19),
 * as its page lists them: the days a new price is told ahead and the first
 * day it may apply; each subscription's version, what it bills each period
 * now and on the current version, and the day it would take it at its next
 * renewal - or why it is not offered.
 */
class CustomerPlanPriceChangesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'currency'      => $this->resource['plan']->currency,
            'notice_days'   => $this->resource['notice_days'],
            'earliest'      => $this->resource['earliest'],
            'subscriptions' => array_map(fn (array $row) => [
                'id'           => $row[0]->id,
                'number'       => $row[0]->number,
                'customer'     => $row[0]->contact?->name,
                'plan_version' => (int) $row[0]->plan_version,
                'from_amount'  => $row[1]['from_amount'],
                'amount'       => $row[1]['amount'],
                'effective_on' => $row[1]['effective_on'],
                'why'          => $row[1]['why'],
            ], $this->resource['rows']),
        ];
    }
}
