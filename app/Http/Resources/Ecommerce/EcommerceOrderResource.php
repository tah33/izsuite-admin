<?php

namespace App\Http\Resources\Ecommerce;

use App\Enums\SalesDocumentStatus;
use App\Http\Resources\Loyalty\LoyaltyGiftCardSoldResource;
use App\Models\User\EcommerceFulfilment;
use App\Models\User\EcommerceFulfilmentLine;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderDelivery;
use App\Models\User\EcommerceOrderDownload;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceOrderLine;
use App\Models\User\EcommercePaymentLink;
use App\Models\User\EcommerceReturn;
use App\Models\User\EcommerceReturnLine;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\SalesPayment;
use App\Models\User\WorkspaceFile;
use App\Services\Api\Subscriptions\CustomerSubscriptionOrders;
use App\Services\Shared\BusinessCalendar;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * An online order on its page in the business (Doc 19 sections 19.18 and
 * 19.19 - Phase F1): its number, storefront, location and when it was
 * placed; its three statuses; its customer as given - a guest or the
 * store's account - and the contact it is for; its addresses; how it is
 * delivered and paid, with the customer's reference; its products - each
 * with where its price came from - and its totals as the store showed them,
 * with its taxes; the customer's note, where the visit came from and the
 * consents given; and its e-mails to the customer. From Phase F2, its
 * invoice once it is confirmed, and when and by whom it was; from Phase F3,
 * what the invoice still owes, its payments, and its payment's failures;
 * from Phase F4, why it is on hold or cancelled, the status a hold goes back
 * to, and - on its page - what may want a look (never its customer's). From
 * Phase G1 its shipments or pickup; from Phase G3a its digital products and
 * services, and their deliveries; from Phase I1a its return requests; from
 * Phase I2a its refunds, and whether anything of it is left to refund.
 *
 * @property EcommerceOrder $resource
 */
class EcommerceOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $order   = $this->resource;
        $contact = $order->contact;

        return [
            'id'                 => $order->id,
            'number'             => $order->number,
            'placed_at'          => $order->placed_at?->toIso8601String(),
            'storefront'         => $order->storefront?->only(['id', 'name', 'code']),
            'location'           => $order->location?->name,
            'status'             => $order->status,
            'payment_status'     => $order->payment_status,
            'fulfilment_status'  => $order->fulfilment_status,
            // Phase F4: on hold, the status it goes back to; why it is on hold, or was cancelled; what may want a look.
            'held_status'        => $order->held_status,
            'status_reason'      => $order->status_reason,
            'review'             => $order->reviewNotes ?? [],
            // Phase F2: its invoice, once confirmed - and when, and by whom.
            'invoice'            => $order->invoice ? ['id' => $order->invoice->id, 'number' => $order->invoice->number, 'balance_due' => (string) $order->invoice->balance_due] : null,
            'confirmed_at'       => $order->confirmed_at?->toIso8601String(),
            'confirmed_by'       => $order->confirmed_at ? ($order->confirmer?->name ?? 'A former member') : null,
            // Phase F3: the payments recorded against its invoice - reversed ones too, as Sales keeps them - and its failed ones.
            'payments'           => $order->invoice ? $order->invoice->payments->where('kind', SalesPayment::PAYMENT)->map(fn (SalesPayment $payment) => [
                'id'        => $payment->id,
                'number'    => $payment->number,
                'date'      => $payment->payment_date,
                'amount'    => (string) $payment->amount,
                'currency'  => $payment->account?->currency ?? $order->currency,
                'account'   => $payment->account?->name,
                'reference' => $payment->reference,
                'reversed'  => ! $payment->isCompleted(),
            ])->values() : [],
            'payment_failures'   => $order->payment_failures,
            'payment_failure'    => $order->payment_failure_reason,
            'currency'           => $order->currency,
            'exchange_rate'      => (string) $order->exchange_rate,
            'prices_include_tax' => $order->prices_include_tax,
            // Phase F5b: as the business kept prices - what a discount's amount is taken as.
            'price_tax_mode'     => $order->price_tax_mode,
            'customer'           => $order->customer,
            'account'            => $order->customerAccount !== null,
            'contact'            => $contact ? ['id' => $contact->id, 'number' => $contact->contact_number, 'name' => $contact->name, 'is_active' => (bool) $contact->is_active, 'created' => $order->contact_created] : null,
            'billing_address'    => $order->billing_address,
            'shipping_address'   => $order->shipping_address,
            // Phase F5a: with the method's or point's id, for its edit to start from.
            'delivery'           => ['kind' => $order->delivery, 'shipping_method_id' => $order->shipping_method_id, 'pickup_point_id' => $order->pickup_point_id, ...($order->delivery_snapshot ?? [])],
            'payment'            => [
                'name'      => $order->payment_snapshot['name'] ?? null,
                'type'      => $order->payment_snapshot['type'] ?? null,
                'reference' => $order->payment_reference,
            ],
            'note'               => $order->customer_note,
            'campaign'           => $order->campaign,
            'consents'           => ['terms_accepted_at' => $order->consents['terms']['accepted_at'] ?? null, 'marketing' => (bool) ($order->consents['marketing'] ?? false)],
            'lines'              => $order->lines->where('kind', EcommerceOrderLine::PRODUCT)->map(fn (EcommerceOrderLine $line) => [
                'id'         => $line->id,
                // Phase F5b: its listing and variant, so its edit knows a product on the order already.
                'catalog_product_id'         => $line->catalog_product_id,
                'catalog_product_variant_id' => $line->catalog_product_variant_id,
                'title'      => $line->title,
                'options'    => $line->options ?? [],
                'sku'        => $line->sku,
                'item_id'    => $line->item_id,
                'quantity'   => (string) $line->quantity,
                'unit_price' => (string) ($line->shown_unit_price ?? $line->unit_price),
                'amount'     => (string) ($line->shown_amount ?? $line->amount),
                'tax'        => $line->tax_name ? "{$line->tax_name} ".rtrim(rtrim((string) $line->tax_rate, '0'), '.').'%' : null,
                'price_list' => $line->price_source === 'price_list' ? ($line->priceList?->name ?? 'A price list since removed') : null,
            ])->values(),
            'totals'             => [
                'subtotal'    => (string) $order->subtotal,
                'shipping'    => (string) $order->shipping_total,
                'discount'    => (string) $order->discount_total,
                'tax_total'   => (string) $order->tax_total,
                'grand_total' => (string) $order->grand_total,
                'gift_cards'  => (string) $order->gift_card_amount,
                'taxes'       => array_map(fn (array $tax) => ['name' => $tax['name'] ?? null, 'rate' => isset($tax['rate']) ? (string) $tax['rate'] : null, 'amount' => (string) ($tax['tax_amount'] ?? '0')], $order->taxes ?? []),
            ],
            // Phase F6a: its payment links, the newest first - what each asks, the methods it offers, to whom and by whom it
            // was sent, until when, and whether active, expired, revoked (and why) or paid - and (Phase F6b) what its customer
            // reported paying by, kept on a link revoked or paid since too.
            'payment_links'      => $order->paymentLinks->map(fn (EcommercePaymentLink $link) => [
                'id'          => $link->id,
                'amount'      => (string) $link->amount,
                'currency'    => $link->currency,
                'methods'     => array_column($link->payment_methods ?? [], 'name'),
                'sent_to'     => $link->sent_to,
                'sent_by'     => $link->creator?->name ?? 'A former member',
                'sent_at'     => $link->created_at?->toIso8601String(),
                'expires_at'  => $link->expires_at->toIso8601String(),
                'state'       => $link->state(),
                'revoked_why' => $link->revoked_why,
                'reported'    => $link->reported_at ? [
                    'at'        => $link->reported_at->toIso8601String(),
                    'method'    => $link->reported_method['name'] ?? null,
                    'reference' => $link->reported_reference,
                ] : null,
            ])->values(),
            // Phase G1: its shipments, or its pickup - each with what it holds, from where, when, by whom, its tracking and the
            // business's notes, delivered or collected when, and why one was cancelled.
            'fulfilments'        => $order->fulfilments->map(fn (EcommerceFulfilment $fulfilment) => [
                'id'              => $fulfilment->id,
                'sequence'        => $fulfilment->sequence,
                'kind'            => $fulfilment->kind,
                'status'          => $fulfilment->status,
                'location'        => $fulfilment->location?->name,
                'fulfilled_on'    => $fulfilment->fulfilled_on?->toDateString(),
                'completed_on'    => $fulfilment->completed_on?->toDateString(),
                'carrier'         => $fulfilment->carrier,
                'tracking_number' => $fulfilment->tracking_number,
                'tracking_url'    => $fulfilment->tracking_url,
                'notes'           => $fulfilment->notes,
                'cancel_reason'   => $fulfilment->cancel_reason,
                'by'              => $fulfilment->creator?->name ?? 'A former member',
                'lines'           => $fulfilment->lines->map(fn (EcommerceFulfilmentLine $line) => [
                    'title'    => $this->titleOf($order, $line->ecommerce_order_line_id),
                    'quantity' => (string) $line->quantity,
                ])->values(),
            ])->values(),
            // Phase G3a: its digital products and services - each as its item delivers it and where it stands, with its
            // delivery's license keys, the note to the customer, when and by whom, and when, by whom and why it was revoked.
            // Doc 20 Phase I4b: a plan bought is under its subscriptions; (Doc 21 Phase H2j) a gift card under its gift cards sold.
            'deliverables'       => $order->lines->where('kind', EcommerceOrderLine::PRODUCT)->where('shipped', false)->reject(fn (EcommerceOrderLine $line) => $line->isSubscription() || $line->isGiftCard())->map(function (EcommerceOrderLine $line) use ($order) {
                $delivery = $order->deliveries->firstWhere('ecommerce_order_line_id', $line->id);

                return [
                    'line_id'       => $line->id,
                    'title'         => $this->titleOf($order, $line->id),
                    'quantity'      => (string) $line->quantity,
                    'kind'          => $line->isService() ? EcommerceOrderDelivery::SERVICE : EcommerceOrderDelivery::DIGITAL,
                    'method'        => $line->isService() ? null : ($delivery?->method ?? $line->deliveryMethod()),
                    'state'         => EcommerceOrderDelivery::stateOf($order, $line, $delivery),
                    'license_keys'  => $delivery?->license_keys ?? [],
                    'note'          => $delivery?->note,
                    'delivered_at'  => $delivery?->delivered_at?->toIso8601String(),
                    'performed_on'  => $delivery?->performed_on?->toDateString(),
                    'by'            => $delivery?->delivered_by ? ($delivery->deliverer?->name ?? 'A former member') : null,
                    'revoked_at'    => $delivery?->revoked_at?->toIso8601String(),
                    'revoked_by'    => $delivery?->revoked_at ? ($delivery->revoker?->name ?? 'A former member') : null,
                    'revoke_reason' => $delivery?->revoke_reason,
                    // Phase G3b: a download's terms, its files with how many times each was downloaded since its count
                    // started, and its latest downloads - when, which file, from where, and whether signed in.
                    'download'      => $delivery?->method === EcommerceOrderDelivery::DOWNLOAD && $delivery->status !== EcommerceOrderDelivery::WAITING ? [
                        'until'  => $delivery->expires_at?->toIso8601String(),
                        'limit'  => $delivery->download_limit,
                        'files'  => $line->digitalFiles()->map(fn (WorkspaceFile $file) => ['name' => $file->name, 'used' => $delivery->usedOf($file->id)])->values(),
                        'latest' => $delivery->downloads->take(10)->map(fn (EcommerceOrderDownload $download) => [
                            'at'      => $download->downloaded_at->toIso8601String(),
                            'file'    => $download->file_name,
                            'ip'      => $download->ip_address,
                            'account' => $download->storefront_customer_id !== null,
                        ])->values(),
                        'total'  => $delivery->downloads->count(),
                    ] : null,
                ];
            })->values(),
            // Phase F5b: the discount given - a percentage of its products, or an amount - and why.
            'discount'           => $order->discount_type ? [
                'type'   => $order->discount_type,
                'value'  => (string) $order->discount_value,
                'reason' => $order->discount_reason,
            ] : null,
            'emails'             => $order->emails->map(fn (EcommerceOrderEmail $email) => [
                'kind'    => $email->kind,
                'to'      => $email->to,
                'status'  => $email->status,
                'sent_at' => $email->sent_at?->toIso8601String(),
                'error'   => $email->status === EcommerceOrderEmail::FAILED ? $email->error : null,
            ])->values(),
            // Phase I1a: its customer's return requests, each opening its View.
            'returns'            => $order->returns->map(fn (EcommerceReturn $return) => [
                'id'           => $return->id,
                'number'       => $return->number,
                'status'       => $return->status,
                'requested_at' => $return->created_at?->toIso8601String(),
                'lines'        => $return->lines->map(fn (EcommerceReturnLine $line) => ['title' => $line->title, 'quantity' => (int) $line->quantity])->all(),
            ])->values(),
            // Phase I2a: its refunds, and whether its invoice - issued - has anything left to refund.
            'refunds'            => EcommerceRefundResource::collection($order->refunds),
            // Doc 21 Phase H2e: the gift cards that paid it as it was placed - each by its number and last four, what it paid and
            // what of it went back since.
            'gift_cards'         => $order->giftCardPayments->map(fn (LoyaltyGiftCardEntry $payment) => [
                // Doc 21 Phase H2f: its card, for its page.
                'card_id'    => $payment->gift_card_id,
                'number'     => $payment->giftCard?->number,
                'last4'      => $payment->giftCard?->last4,
                'amount'     => bcmul((string) $payment->amount, '-1', 2),
                'given_back' => $payment->givenBack(),
            ])->values(),
            'refundable'         => $order->invoice !== null && $order->invoice->status === SalesDocumentStatus::Issued
                && bccomp(bcsub((string) $order->invoice->grand_total, (string) $order->invoice->credited_amount, 2), '0', 2) > 0,
            // Doc 20 Phase I4b: the plans it sold, each with whether its subscription is made - as the order is confirmed - and,
            // for whoever may see it, its number and where it stands.
            'subscriptions'      => array_map(fn (array $row) => [
                'line_id'      => $row['line']->id,
                'title'        => $this->titleOf($order, $row['line']->id),
                'plan'         => $row['line']->plan ? "{$row['line']->plan->name} ({$row['line']->plan->code})" : null,
                'made'         => $row['made'],
                'subscription' => $row['subscription'] ? [
                    'id'      => $row['subscription']->id,
                    'number'  => $row['subscription']->number,
                    'status'  => $row['subscription']->status,
                    'dunning' => $row['subscription']->dunning,
                ] : null,
            ], app(CustomerSubscriptionOrders::class)->ofOrder($order)),
            // Doc 21 Phase H2j: the gift cards its invoice sold - those taken back too - as the invoice's page lists them: never
            // their codes.
            'gift_cards_sold'    => LoyaltyGiftCardSoldResource::collection($this->cardsSold($order)),
        ];
    }

    /** Doc 21 Phase H2j: the gift cards $order's invoice sold, each with where it stands on its business's today. */
    private function cardsSold(EcommerceOrder $order): Collection
    {
        $cards = $order->invoice?->giftCardsSold ?? collect();

        if ($cards->isNotEmpty()) {
            $today = app(BusinessCalendar::class)->today($order->workspace)->toDateString();

            $cards->each(function (LoyaltyGiftCard $card) use ($today) {
                $card->currentState = $card->stateOn($today);
            });
        }

        return $cards;
    }

    /** Phase G1: the order's product $lineId as a fulfilment names it - its title, and its options. */
    private function titleOf(EcommerceOrder $order, int $lineId): string
    {
        $line = $order->lines->firstWhere('id', $lineId);

        return $line ? $line->title.(($line->options ?? []) !== [] ? ' ('.implode(', ', array_column($line->options, 'value')).')' : '') : 'A product since removed';
    }
}
