<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A loyalty programme's tier (Doc 21 Phase F3a), as its programme's page
 * lists it and its form changes it: its level, name, what qualifies for it
 * and over how long, its multiplier, how it is reached and lost, its
 * benefits, its status, and how many members hold it.
 */
class LoyaltyTierResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'level'         => $this->level,
            'name'          => $this->name,
            'basis'         => $this->basis,
            'threshold'     => $this->threshold,
            'period_months' => $this->period_months,
            'multiplier'    => $this->multiplier,
            'upgrade'       => $this->upgrade,
            'downgrade'     => $this->downgrade,
            'grace_days'    => $this->grace_days,
            'benefits'      => $this->benefits,
            'status'        => $this->status,
            'members'       => (int) ($this->members ?? 0),
        ];
    }
}
