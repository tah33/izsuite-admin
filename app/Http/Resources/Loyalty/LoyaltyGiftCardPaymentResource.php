<?php

namespace App\Http\Resources\Loyalty;

use App\Http\Resources\Concerns\HidesValues;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase H2a: a gift card taken as a payment of an invoice - the card,
 * by its number and last four alone, what it paid, when and by whom, what of
 * it was given back (Phase H2c: a Point of Sale return gives back a share),
 * and, once all of it was, when and by whom. What it paid and what was given
 * back are hidden from whoever does not see Sales values, as a payment's are.
 *
 * @mixin \App\Models\User\LoyaltyGiftCardEntry
 */
class LoyaltyGiftCardPaymentResource extends JsonResource
{
    use HidesValues;

    public function toArray(Request $request): array
    {
        $back = bccomp($this->resource->standing(), '0', 2) <= 0 ? $this->restorings->last() : null;

        return $this->hideValues('sales', [
            'id'            => $this->id,
            'card'          => ['id' => $this->gift_card_id, 'number' => $this->giftCard?->number, 'last4' => $this->giftCard?->last4],
            'amount'        => bcmul((string) $this->amount, '-1', 2),
            'paid_on'       => $this->occurred_on?->toDateString(),
            'by'            => $this->creator?->name,
            'given_back'    => $this->resource->givenBack(),
            'given_back_on' => $back?->occurred_on?->toDateString(),
            'given_back_by' => $back?->creator?->name,
        ], ['amount', 'given_back']);
    }
}
