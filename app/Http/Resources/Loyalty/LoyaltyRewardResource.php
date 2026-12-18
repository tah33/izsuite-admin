<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase G4a: a loyalty programme's reward as its list and form show
 * it - what it takes and gives, its code's days and least sale, its status,
 * and how many times members redeemed it and did not cancel.
 */
class LoyaltyRewardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'name'         => $this->name,
            'description'  => $this->description,
            'points'       => $this->points,
            'kind'         => $this->kind,
            'value'        => $this->value,
            'max_discount' => $this->max_discount,
            'item'         => $this->item_id ? ['id' => $this->item_id, 'name' => $this->item?->name] : null,
            'minimum'      => $this->minimum,
            'valid_days'   => $this->valid_days,
            'status'       => $this->status,
            'redeemed'     => (int) ($this->redeemed ?? 0),
        ];
    }
}
