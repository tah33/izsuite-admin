<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A customer group, as its list and its page show it (Doc 21 Phase B1): with how many contacts are in it. */
class CustomerGroupResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'name'          => $this->name,
            'description'   => $this->description,
            'members_count' => (int) $this->members_count,
        ];
    }
}
