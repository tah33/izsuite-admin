<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceRefund;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of an online order's refunds as its customer sees it on their order's
 * page (Doc 19 Phase I2a): the day, what was refunded, what went back and by
 * which method, and what is kept as their credit - never the business's
 * reason or its credit note.
 *
 * @property EcommerceRefund $resource
 */
class StoreRefundResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $refund = $this->resource;

        return [
            'at'       => $refund->created_at?->toIso8601String(),
            'total'    => (string) $refund->total,
            'refunded' => (string) $refund->refunded,
            // Doc 21 Phase H2e: what went back to the gift cards that paid it.
            'gift_cards_back' => (string) $refund->gift_card_refunded,
            'kept'     => (string) $refund->kept,
            'method'   => $refund->method_name,
        ];
    }
}
