<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** What Loyalty's Overview is narrowed to (Doc 21 Phase I3a): the customer groups and its programmes. */
class LoyaltyOverviewOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'groups'     => $this->resource['groups']->map(fn ($group) => ['id' => $group->id, 'name' => $group->name])->values(),
            'programmes' => $this->resource['programmes']->map(fn ($programme) => ['id' => $programme->id, 'name' => $programme->name])->values(),
        ];
    }
}
