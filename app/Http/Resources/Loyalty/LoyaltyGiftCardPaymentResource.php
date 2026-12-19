<?php

namespace App\Http\Resources\Loyalty;

use App\Http\Resources\Concerns\HidesValues;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase H2a: a gift card taken as a payment of an invoice - the card,
 * by its number and last four alone, what it paid, when and by whom, and
 * whether, when and by whom it was given back. What it paid is hidden from
 * whoever does not see Sales values, as a payment's is.
 *
 * @mixin \App\Models\User\LoyaltyGiftCardEntry
 */
class LoyaltyGiftCardPaymentResource extends JsonResource
{
    use HidesValues;

    public function toArray(Request $request): array
    {
        $back = $this->restoring;

        return $this->hideValues('sales', [
            'id'            => $this->id,
            'card'          => ['id' => $this->gift_card_id, 'number' => $this->giftCard?->number, 'last4' => $this->giftCard?->last4],
            'amount'        => bcmul((string) $this->amount, '-1', 2),
            'paid_on'       => $this->occurred_on?->toDateString(),
            'by'            => $this->creator?->name,
            'given_back_on' => $back?->occurred_on?->toDateString(),
            'given_back_by' => $back?->creator?->name,
        ], ['amount']);
    }
}
