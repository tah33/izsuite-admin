<?php

namespace App\Http\Resources\Pos;

use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\PosOrderPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A POS sale as the selling screen shows it, completed or waiting for its
 * payment (Doc 18 Phase C2, section 18.10):
 * its receipt number, total and the change given, and how it was paid -
 * and (Phase C4) its customer's e-mail address, to send the receipt to. It
 * answers the sale's completion alone: each gift card it sold is given here
 * with its whole code (Doc 21 Phase H2i).
 */
class PosOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'       => $this->id,
            'number'   => $this->number,
            // Section 18.10: completed, payment_pending or cancelled.
            'status'   => $this->status,
            'total'    => (string) $this->grand_total,
            'change'   => (string) $this->change_given,
            // Phase D2: a payment waiting to be confirmed says so.
            'payments' => $this->payments->where('status', '!=', PosOrderPayment::DECLINED)
                ->map(fn (PosOrderPayment $payment) => ['method' => $payment->method_name, 'amount' => (string) $payment->amount, 'pending' => $payment->isPending()])->values()->all(),
            'email'    => $this->contact?->email,
            // Phase D3a: what was left on the customer's account, and a warning that they are over their credit limit.
            'on_account'     => (string) $this->on_account,
            'credit_warning' => $this->resource->creditWarning,
            // Phase D3b: how much of the customer's own credit paid it.
            'credit'         => (string) $this->credit_applied,
            // Doc 21 Phase H2c: each gift card that paid it, by its last four - what it paid, and what it has left.
            'gift_cards'     => $this->giftCardPayments->map(fn (LoyaltyGiftCardEntry $entry) => [
                'number' => $entry->giftCard?->number, 'last4' => $entry->giftCard?->last4, 'amount' => bcmul((string) $entry->amount, '-1', 2), 'left' => (string) $entry->balance_after,
            ])->all(),
            // Doc 21 Phase H2i: each gift card it sold, with its whole code - this answer and its receipt's first copy alone give them - and how many more it gives once paid in full.
            'gift_cards_sold' => ($this->resource->giftCardsSold ?? collect())->map(fn (LoyaltyGiftCard $card) => [
                'number' => $card->number, 'last4' => $card->last4, 'value' => (string) $card->initial_value, 'code' => LoyaltyGiftCard::written($card->code),
            ])->values()->all(),
            'gift_cards_owed' => $this->resource->giftCardsOwed,
            // Phase D4: its customer - a formal invoice is for a named one.
            'contact_id'     => $this->contact_id,
            // Phase E3: the exchange's return that paid it, how much, and the difference paid back in cash.
            'exchange'       => $this->exchange_return_id === null ? null : [
                'number' => $this->exchangeReturn?->number, 'amount' => (string) $this->exchange_credit, 'paid_back' => (string) $this->exchange_refunded,
            ],
        ];
    }
}
