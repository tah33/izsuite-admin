<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** How many of each record choose their customers by a group (Doc 21 Phase K1), for its Delete dialog to say. */
class CustomerGroupUsesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'price_lists' => $this->resource['price_lists'],
            'programmes'  => $this->resource['programmes'],
            'coupons'     => $this->resource['coupons'],
            'audiences'   => $this->resource['audiences'],
            'journeys'    => $this->resource['journeys'],
        ];
    }
}
