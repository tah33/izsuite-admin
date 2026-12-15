<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a customer's subscriptions bring each month, for their contact page
 * (Doc 20 Phase I2a): their MRR in the base currency, how many of theirs are
 * billed now, and how many of those bill in a currency without a rate today.
 */
class CustomerSubscriptionCustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'currency'      => $this->resource['currency'],
            'mrr'           => $this->resource['mrr']['total'],
            'unrated'       => $this->resource['mrr']['unrated'],
            'subscriptions' => $this->resource['subscriptions'],
        ];
    }
}
