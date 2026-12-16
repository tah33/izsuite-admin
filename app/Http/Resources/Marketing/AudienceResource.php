<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** An audience (Doc 21 Phase B2a): its name, description and type, and how many contacts are in it. */
class AudienceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'name'          => $this->name,
            'description'   => $this->description,
            'type'          => $this->type,
            'members_count' => (int) $this->members_count,
        ];
    }
}
