<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a loyalty member is added to (Doc 21 Phase F2a): the programmes the
 * user sees that take members - active or paused - each with what its
 * points are called. The customer is searched for among the contacts.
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
