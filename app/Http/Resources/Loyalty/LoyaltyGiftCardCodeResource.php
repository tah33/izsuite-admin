<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Doc 21 Phase H1a: a gift card's whole code, asked for by whoever manages gift cards. */
class LoyaltyGiftCardCodeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['code' => (string) $this->resource];
    }
}
