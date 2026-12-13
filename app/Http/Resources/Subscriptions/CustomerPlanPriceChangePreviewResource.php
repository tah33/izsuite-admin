<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a plan's new prices would come to for the subscriptions chosen (Doc
 * 20 Phase E4a - 20.19): whether each customer is asked to accept it, and
 * each one's day, what it bills each period now and from then, and whether
 * its customer has an e-mail address to be told at.
 */
class CustomerPlanPriceChangePreviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'needs_answer'  => $this->resource['needs_answer'],
            'subscriptions' => array_map(fn (array $row) => [
                'id'           => $row[0]->id,
                'number'       => $row[0]->number,
                'customer'     => $row[0]->contact?->name,
                'from_amount'  => $row[1]['from_amount'],
                'amount'       => $row[1]['amount'],
                'effective_on' => $row[1]['effective_on'],
                'has_email'    => filled($row[0]->contact?->email),
            ], $this->resource['rows']),
        ];
    }
}
