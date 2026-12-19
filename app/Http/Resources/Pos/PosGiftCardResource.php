<?php

namespace App\Http\Resources\Pos;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A gift card as the register sees it (Doc 21 Phase H2c): by its number and
 * last four - never its code - where it stands today, what it has left, in
 * which currency, and its last day.
 *
 * @mixin \App\Models\User\LoyaltyGiftCard
 */
class PosGiftCardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'number'     => $this->number,
            'last4'      => $this->last4,
            'state'      => $this->currentState,
            'balance'    => (string) $this->balance,
            'currency'   => $this->currency,
            'expires_on' => $this->expires_on?->toDateString(),
        ];
    }
}
