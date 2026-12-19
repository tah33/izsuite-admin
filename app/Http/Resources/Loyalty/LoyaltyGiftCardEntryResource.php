<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Doc 21 Phase H1a: a line of a gift card's history - what moved, the balance it left, why, when and by whom. */
class LoyaltyGiftCardEntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'type'          => $this->type,
            'amount'        => $this->amount,
            'balance_after' => $this->balance_after,
            'reason'        => $this->reason,
            'occurred_on'   => $this->occurred_on?->toDateString(),
            'by'            => $this->creator?->name,
            // Doc 21 Phase H2a: the invoice it was taken for, or given back from.
            'invoice'       => $this->sales_document_id ? ['id' => $this->sales_document_id, 'number' => $this->salesDocument?->number] : null,
            // Doc 21 Phase H2e: the online order it was taken for at checkout, or given back from.
            'order'         => $this->ecommerce_order_id ? ['id' => $this->ecommerce_order_id, 'number' => $this->ecommerceOrder?->number] : null,
            'created_at'    => $this->created_at?->toIso8601String(),
        ];
    }
}
