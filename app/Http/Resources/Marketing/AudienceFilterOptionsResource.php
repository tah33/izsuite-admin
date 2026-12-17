<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a dynamic audience's rules pick from that is the business's own (Doc
 * 21 Phase B2b): its customer groups by name, and its CRM lead sources in
 * their order - one turned off too, as old leads keep it. From Phase B3a its
 * item categories and brands, its subscription plans - one archived too -
 * and the base currency amounts spent are in.
 */
class AudienceFilterOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'customer_groups' => $this->resource['customer_groups']->map(fn ($group) => ['id' => $group->id, 'name' => $group->name])->values()->all(),
            'lead_sources'    => $this->resource['lead_sources']->map(fn ($source) => ['id' => $source->id, 'name' => $source->name, 'is_active' => (bool) $source->is_active])->values()->all(),
            'categories'      => $this->resource['categories']->map(fn ($category) => ['id' => $category->id, 'name' => $category->name])->values()->all(),
            'brands'          => $this->resource['brands']->map(fn ($brand) => ['id' => $brand->id, 'name' => $brand->name])->values()->all(),
            'plans'           => $this->resource['plans']->map(fn ($plan) => ['id' => $plan->id, 'name' => $plan->name, 'status' => $plan->status])->values()->all(),
            'currency'        => $this->resource['currency'],
        ];
    }
}
