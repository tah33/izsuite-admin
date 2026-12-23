<?php

namespace App\Http\Resources\Items;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A category or a brand: how many of the business's items carry it, whether other items can be given it, and whether anything uses it. */
class ItemLabelResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'name'        => $this->name,
            'items_count' => $this->whenCounted('items'),
            'is_active'   => $this->is_active,
            'in_use'      => (bool) $this->in_use,
        ];
    }
}
