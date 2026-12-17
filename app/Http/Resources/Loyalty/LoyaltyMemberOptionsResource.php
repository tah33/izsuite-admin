<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The programmes of loyalty members (Doc 21 Phases F2a and F2b): those the
 * user sees that are or were active, each with what its points are called
 * and its status - the members' list is filtered by any, and members join
 * the active and paused. The customer is searched for among the contacts.
 */
class LoyaltyMemberOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'programmes' => $this->resource->map(fn ($programme) => [
                'id'          => $programme->id,
                'name'        => $programme->name,
                'points_name' => $programme->points_name,
                'status'      => $programme->status,
            ])->values(),
        ];
    }
}
