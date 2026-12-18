<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Doc 21 Phase G2a: one of a coupon's uses - its sale, customer and what it took off - on the coupon's page. */
class LoyaltyCouponRedemptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'channel'     => $this->channel,
            'sale'        => $this->salesDocument ? ['id' => $this->salesDocument->id, 'number' => $this->salesDocument->number] : null,
            // Doc 21 Phase G2e: the online order it was taken on - its sale once the order is confirmed.
            'order'       => $this->ecommerceOrder ? ['id' => $this->ecommerceOrder->id, 'number' => $this->ecommerceOrder->number] : null,
            'customer'    => $this->contact?->name,
            'amount'      => $this->amount,
            'currency'    => $this->currency,
            'redeemed_at' => $this->redeemed_at?->toIso8601String(),
            'released_at' => $this->released_at?->toIso8601String(),
        ];
    }
}
