<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\EcommerceFulfilment;
use App\Models\User\EcommerceFulfilmentLine;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderDelivery;
use App\Models\User\EcommerceOrderLine;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\WorkspaceFile;
use App\Services\Api\Ecommerce\EcommerceOrderProgress;
use App\Services\Api\Subscriptions\CustomerSubscriptionOrders;
use App\Services\Documents\DocumentLinks;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An online order as its customer sees it (Doc 19 Phase D4): its number and
 * when it was placed, its three statuses, the customer's details and
 * addresses as given, how it is delivered (a method with its price and days,
 * quoted after the order or not, or a pickup point with its instructions)
 * and paid (the method's instructions, and the reference given), its
 * products as the store showed them, and its totals. Its own link's key
 * comes only once, when it is placed. From Phase F2, its invoice once the
 * order is confirmed - its number and secure link, while the link works;
 * from Phase G1, its shipments with their tracking, or its pickup; from
 * Phase G3a, its digital products and services, and what each delivered;
 * from Phase I1a, its return requests and what may be asked to return; from
 * Phase I2a, its refunds.
 *
 * @property EcommerceOrder $resource
 */
class StoreOrderResource extends JsonResource
{
    public function __construct(EcommerceOrder $order, private ?string $key = null)
    {
        parent::__construct($order);
    }

    public function toArray(Request $request): array
    {
        $order = $this->resource;

        return [
            'number'             => $order->number,
            'key'                => $this->key,
            'placed_at'          => $order->placed_at?->toIso8601String(),
            'status'             => $order->status,
            'payment_status'     => $order->payment_status,
            'fulfilment_status'  => $order->fulfilment_status,
            'invoice'            => ($link = $order->invoice?->activeLink) ? ['number' => $order->invoice->number, 'url' => app(DocumentLinks::class)->url($link)] : null,
            'currency'           => $order->currency,
            'prices_include_tax' => $order->prices_include_tax,
            'customer'           => $order->customer,
            'billing_address'    => $order->billing_address,
            'shipping_address'   => $order->shipping_address,
            'delivery'           => ['kind' => $order->delivery, ...($order->delivery_snapshot ?? [])],
            'payment'            => [
                'name'         => ($order->payment_snapshot['type'] ?? null) === EcommerceOrder::GIFT_CARD_PAYMENT['type'] ? __('Gift card') : $order->payment_snapshot['name'] ?? null,
                'type'         => $order->payment_snapshot['type'] ?? null,
                'instructions' => $order->payment_snapshot['instructions'] ?? null,
                'reference'    => $order->payment_reference,
            ],
            'note'               => $order->customer_note,
            'lines'              => $order->lines->where('kind', EcommerceOrderLine::PRODUCT)->map(fn (EcommerceOrderLine $line) => [
                'title'      => $line->title,
                'options'    => $line->options ?? [],
                'sku'        => $line->sku,
                'quantity'   => (int) $line->quantity,
                'unit_price' => $line->shown_unit_price,
                'amount'     => $line->shown_amount,
            ])->values(),
            // Phases H1 and H2a: the discounts it took - each by its name, a code's with its code, and its share of the
            // discount - while its discount is theirs.
            'discounts'          => $order->promotionsShown(),
            // Doc 21 Phase H2e: the gift cards that paid it as it was placed - each by its last four, and what it paid.
            'gift_cards'         => $order->giftCardPayments->map(fn (LoyaltyGiftCardEntry $payment) => ['last4' => $payment->giftCard?->last4, 'amount' => bcmul((string) $payment->amount, '-1', 2)])->values(),
            'totals'             => [
                'subtotal'    => $order->subtotal,
                'shipping'    => $order->shipping_total,
                // Phase F5b: what a discount given by the business takes off - never why.
                'discount'    => $order->discount_total,
                'tax_total'   => $order->tax_total,
                'grand_total' => $order->grand_total,
                'gift_cards'  => (string) $order->gift_card_amount,
            ],
            // Doc 21 Phase H2f: what is left to pay - what its invoice owes once it is confirmed, until then what its gift cards leave.
            'to_pay'             => $order->invoice ? (string) $order->invoice->balance_due : $order->leftToPay(),
            // Phase G1: its shipments, or its pickup, as they stand - never one cancelled, nor the business's notes.
            'fulfilments'        => $order->fulfilments->where('status', '!=', EcommerceFulfilment::CANCELLED)->map(fn (EcommerceFulfilment $fulfilment) => [
                'kind'            => $fulfilment->kind,
                'sequence'        => $fulfilment->sequence,
                'status'          => $fulfilment->status,
                'fulfilled_on'    => $fulfilment->fulfilled_on?->toDateString(),
                'completed_on'    => $fulfilment->completed_on?->toDateString(),
                'carrier'         => $fulfilment->carrier,
                'tracking_number' => $fulfilment->tracking_number,
                'tracking_url'    => $fulfilment->tracking_url,
                'lines'           => $fulfilment->lines->map(fn (EcommerceFulfilmentLine $line) => [
                    'title'    => $order->lines->firstWhere('id', $line->ecommerce_order_line_id)?->title,
                    'quantity' => (int) $line->quantity,
                ])->values(),
            ])->values(),
            // Phase G3a: its digital products and services, as they stand - a product's keys, the note and its item's
            // instructions only while it is delivered (19.28: nothing protected before it is paid, or once revoked), a
            // service's day and note once performed; never why access was revoked.
            // Doc 20 Phase I4b: a plan bought is under its subscriptions; (Doc 21 Phase H2j) a gift card under its gift cards.
            'deliverables'       => $order->lines->where('kind', EcommerceOrderLine::PRODUCT)->where('shipped', false)->reject(fn (EcommerceOrderLine $line) => $line->isSubscription() || $line->isGiftCard())->map(function (EcommerceOrderLine $line) use ($order) {
                $delivery = $order->deliveries->firstWhere('ecommerce_order_line_id', $line->id);
                $state    = EcommerceOrderDelivery::stateOf($order, $line, $delivery);
                $open     = $state === EcommerceOrderDelivery::DELIVERED;

                return [
                    'title'        => $line->title,
                    'options'      => array_column($line->options ?? [], 'value'),
                    'quantity'     => (int) $line->quantity,
                    'kind'         => $line->isService() ? EcommerceOrderDelivery::SERVICE : EcommerceOrderDelivery::DIGITAL,
                    'method'       => $line->isService() ? null : ($delivery?->method ?? $line->deliveryMethod()),
                    'state'        => $state,
                    'license_keys' => $open ? ($delivery->license_keys ?? []) : [],
                    'note'         => $open || $state === EcommerceOrderDelivery::PERFORMED ? $delivery->note : null,
                    'instructions' => $open ? $line->item?->delivery_instructions : null,
                    'performed_on' => $delivery?->performed_on?->toDateString(),
                    // Phase G3b: a delivered download's files, each with how many more times it may be downloaded (null: no
                    // limit), until when, and whether the customer must be signed in to their account for it.
                    'download'     => $open && $delivery->method === EcommerceOrderDelivery::DOWNLOAD ? [
                        'id'            => $delivery->id,
                        'until'         => $delivery->expires_at?->toIso8601String(),
                        'needs_account' => $order->downloadsNeedAccount,
                        'files'         => $line->digitalFiles()->map(fn (WorkspaceFile $file) => [
                            'id'   => $file->id,
                            'name' => $file->name,
                            'size' => $file->size,
                            'left' => $delivery->leftOf($file->id),
                        ])->values(),
                    ] : null,
                ];
            })->values(),
            // Phase I1a: its return requests, and what may be asked to return today - each product by its line, how many
            // are left and until when - on its own page (none worked out elsewhere).
            'returns'            => $order->relationLoaded('returns') ? StoreReturnResource::collection($order->returns) : [],
            'returnable'         => StoreReturnableResource::collection(array_values($order->returnOffer ?? [])),
            // Phase I2a: its refunds - what went back, and what is kept as credit.
            'refunds'            => $order->relationLoaded('refunds') ? StoreRefundResource::collection($order->refunds) : [],
            // Doc 20 Phase I4b: the plans bought, each with its subscription once made - its number, where it stands, and
            // when it is billed next or ends - none for an order cancelled before it was confirmed.
            'subscriptions'      => array_map(fn (array $row) => [
                'title'          => $row['line']->title,
                'plan'           => $row['line']->plan?->name,
                'number'         => $row['subscription']?->number,
                'status'         => $row['subscription'] ? $this->standing($row['subscription']) : null,
                'next_billed_on' => $row['subscription'] ? $this->billedNext($row['subscription']) : null,
                'ends_on'        => in_array($row['subscription']?->status, [CustomerSubscription::ACTIVE, CustomerSubscription::CANCELLATION_SCHEDULED, CustomerSubscription::PAUSED], true) ? $row['subscription']->cancels_on?->toDateString() : null,
            ], app(CustomerSubscriptionOrders::class)->forCustomer($order)),
            // Doc 21 Phase H2j: the gift cards it bought, once given - each by its number, last four and value, and whether it was
            // taken back since: their codes go only by e-mail.
            'gift_cards_sold'    => ($order->invoice?->giftCardsSold ?? collect())->map(fn (LoyaltyGiftCard $card) => [
                'number'     => $card->number,
                'last4'      => $card->last4,
                'value'      => (string) $card->initial_value,
                'taken_back' => $card->taken_back_at !== null,
            ])->values(),
            // Doc 21 Phase H2k: how many it bought are still to be given.
            'gift_cards_owed'    => app(EcommerceOrderProgress::class)->giftCardsOwed($order),
        ];
    }


    /** Doc 20 Phase I4b: where $subscription stands for its customer - active (or past due), its cancellation scheduled, paused, cancelled or expired. */
    private function standing(CustomerSubscription $subscription): string
    {
        return $subscription->status === CustomerSubscription::ACTIVE && $subscription->dunning === CustomerSubscription::PAST_DUE ? CustomerSubscription::PAST_DUE : $subscription->status;
    }

    /** Doc 20 Phase I4b: the day $subscription is billed next while it runs - none once its cancellation comes first. */
    private function billedNext(CustomerSubscription $subscription): ?string
    {
        $next = $subscription->next_invoice_date;
        $ends = $subscription->cancels_on;

        if (! in_array($subscription->status, [CustomerSubscription::ACTIVE, CustomerSubscription::CANCELLATION_SCHEDULED], true) || $next === null
            || ($ends !== null && ($subscription->timing === CustomerPlan::IN_ARREARS ? $next->gt($ends) : $next->gte($ends)))) {
            return null;
        }

        return $next->toDateString();
    }
}
