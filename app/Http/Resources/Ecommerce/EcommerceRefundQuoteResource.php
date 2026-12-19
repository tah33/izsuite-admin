<?php

namespace App\Http\Resources\Ecommerce;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a refund of an online order would credit as its form stands (Doc 19
 * Phase I2a): its total and tax, as its credit note works them out, and what
 * of it could be paid back.
 *
 * @property array{total: string, tax_total: string, back: string} $resource
 */
class EcommerceRefundQuoteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'total'     => (string) $this->resource['total'],
            'tax_total' => (string) $this->resource['tax_total'],
            // Doc 21 Phase H2e: what goes back to the gift cards that paid it, before any money.
            'gift_cards' => (string) $this->resource['gift_cards'],
            'back'      => (string) $this->resource['back'],
        ];
    }
}
