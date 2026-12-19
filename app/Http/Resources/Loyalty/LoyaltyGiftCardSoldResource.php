<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase H2g: a gift card an invoice sold, as its Gift Cards Sold panel
 * lists it - where it stands today, or taken back by a credit note or the
 * invoice voided. Never its code.
 */
class LoyaltyGiftCardSoldResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'      => $this->id,
            'number'  => $this->number,
            'last4'   => $this->last4,
            'value'   => $this->initial_value,
            'balance' => $this->balance,
            'status'  => $this->taken_back_at ? 'taken_back' : ($this->currentState ?? $this->status),
        ];
    }
}
