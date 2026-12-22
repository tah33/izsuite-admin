<?php

namespace App\Http\Resources\Sales;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** What a price list's form chooses from (Doc 21 Phase K1): the business's customer groups. Its items, locations and the rest have lists of their own. */
class PriceListOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'groups' => $this->resource['groups']->map(fn ($group) => ['id' => $group->id, 'name' => $group->name])->values(),
        ];
    }
}
