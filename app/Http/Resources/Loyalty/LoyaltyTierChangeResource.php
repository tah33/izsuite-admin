<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A change of a loyalty member's tier (Doc 21 Phase F3a), as their page
 * lists it: from which tier to which, by name - none for no tier - up or
 * down, why, when, and who made it: a user, the daily review or the system.
 */
class LoyaltyTierChangeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'from'        => $this->fromTier?->name,
            'to'          => $this->toTier?->name,
            'direction'   => $this->direction,
            'reason'      => $this->reason,
            'occurred_on' => $this->occurred_on?->toDateString(),
            'by'          => $this->user?->name,
            'source'      => $this->source,
        ];
    }
}
