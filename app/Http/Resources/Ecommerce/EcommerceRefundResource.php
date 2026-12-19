<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceRefund;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of an online order's refunds as its page and its return's View show it
 * (Doc 19 Phase I2a): when and by whom, its credit note, what it credited,
 * paid back - by which method - and kept as the customer's credit, why, and
 * the return it refunded.
 *
 * @property EcommerceRefund $resource
 */
class EcommerceRefundResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $refund = $this->resource;

        return [
            'id'          => $refund->id,
            // Phase J2c: its refund receipt's number - none for one that paid nothing back.
            'number'      => $refund->number,
            'at'          => $refund->created_at?->toIso8601String(),
            'by'          => $refund->creator ? trim("{$refund->creator->first_name} {$refund->creator->last_name}") : null,
            'credit_note' => $refund->creditNote ? ['id' => $refund->creditNote->id, 'number' => $refund->creditNote->number] : null,
            'total'       => (string) $refund->total,
            'refunded'    => (string) $refund->refunded,
            // Doc 21 Phase H2e: what went back to the gift cards that paid the order - each by its number and last four, and how much.
            'gift_cards_back' => (string) $refund->gift_card_refunded,
            'gift_cards'  => array_map(fn (array $card) => ['number' => $card['number'], 'last4' => $card['last4'], 'amount' => $card['amount']], $refund->gift_cards ?? []),
            'kept'        => (string) $refund->kept,
            'method'      => $refund->method_name,
            // Phase I2b: why it went back by another of the store's methods.
            'method_reason' => $refund->method_reason,
            'reason'      => $refund->reason,
            'return'      => $refund->return ? ['id' => $refund->return->id, 'number' => $refund->return->number] : null,
        ];
    }
}
