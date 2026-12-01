<?php

namespace App\Http\Resources\Reports;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** eCommerce's report choices (Doc 19 Phase J3): each storefront by its name. */
class EcommerceReportChoicesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'storefronts' => $this->resource['storefronts']->map(fn ($storefront) => ['id' => $storefront->id, 'name' => $storefront->name])->values(),
        ];
    }
}
