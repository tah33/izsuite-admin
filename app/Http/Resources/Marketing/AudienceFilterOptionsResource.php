<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a dynamic audience's rules pick from that is the business's own (Doc
 * 21 Phase B2b): its customer groups by name, and its CRM lead sources in
 * their order - one turned off too, as old leads keep it.
 */
class AudienceFilterOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'customer_groups' => $this->resource['customer_groups']->map(fn ($group) => ['id' => $group->id, 'name' => $group->name])->values()->all(),
            'lead_sources'    => $this->resource['lead_sources']->map(fn ($source) => ['id' => $source->id, 'name' => $source->name, 'is_active' => (bool) $source->is_active])->values()->all(),
        ];
    }
}
