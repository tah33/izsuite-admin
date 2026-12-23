<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderEmail;
use App\Support\EmailSentence;

/**
 * What an online order's e-mail to its customer is called and begins with
 * (Doc 19 section 19.35), by its kind: its subject, the sentence before its
 * products and its button's words - in the language the store speaks as it
 * is written (StoreLanguage).
 */
class StoreOrderEmailWords
{
    /** The subject of $order's e-mail of $kind - with $details as it was queued, and how many gift $cards it gives. */
    public function subject(EcommerceOrder $order, string $kind, array $details, int $cards): string
    {
        $with    = ['number' => $order->number, 'store' => $order->storefront->name];
        $titleOf = fn (mixed $line) => $order->lines->firstWhere('id', $line)?->title;

        return match ($kind) {
            EcommerceOrderEmail::ORDER_CONFIRMED  => __('Your order :number at :store is confirmed', $with),
            EcommerceOrderEmail::PAYMENT_RECEIVED => __('Payment received for your order :number at :store', $with),
            EcommerceOrderEmail::PAYMENT_FAILED   => __('Your payment for order :number at :store was not received', $with),
            EcommerceOrderEmail::ORDER_CANCELLED  => __('Your order :number at :store is cancelled', $with),
            EcommerceOrderEmail::PAYMENT_LINK     => __('Pay for your order :number at :store', $with),
            EcommerceOrderEmail::ORDER_SHIPPED    => __('Your order :number at :store is on its way', $with),
            EcommerceOrderEmail::ORDER_READY      => __('Your order :number at :store is ready to collect', $with),
            EcommerceOrderEmail::ORDER_DELIVERED  => $order->delivery === EcommerceOrder::PICKUP
                ? __('You collected your order :number at :store', $with)
                : __('Your order :number at :store was delivered', $with),
            // Phase G3a: one product by its title, several together.
            EcommerceOrderEmail::DIGITAL_DELIVERED => count($details['lines'] ?? []) === 1
                ? __(':product from your order :number at :store is ready', [...$with, 'product' => $titleOf($details['lines'][0]) ?? __('Your digital product')])
                : __('Your digital products from order :number at :store are ready', $with),
            EcommerceOrderEmail::SERVICE_PERFORMED => __(':product from your order :number at :store is done', [...$with, 'product' => $titleOf($details['line'] ?? 0) ?? __('Your service')]),
            // Doc 21 Phase H2j: its gift cards, with their codes.
            EcommerceOrderEmail::GIFT_CARDS_DELIVERED => $cards > 1
                ? __('Your gift cards from order :number at :store are ready', $with)
                : __('Your gift card from your order :number at :store is ready', $with),
            default                               => __('Your order :number at :store', $with),
        };
    }

    /** The sentence before the products of an e-mail of $kind (EmailSentence): $shown holds what its views show of the order (StoreOrderMailer). */
    public function lead(EcommerceOrder $order, string $kind, array $shown): string
    {
        $bold = fn (string $key) => EmailSentence::bold($shown[$key] ?? '');
        $with = ['number' => $bold('number'), 'date' => $shown['placed_on']];

        return match ($kind) {
            EcommerceOrderEmail::ORDER_CONFIRMED  => __('Your order :number, placed on :date, is confirmed. Its invoice is :invoice. Here is what you ordered:', [...$with, 'invoice' => $bold('invoice')]),
            EcommerceOrderEmail::PAYMENT_RECEIVED => $shown['reference']
                ? __('We have received your payment of :amount for your order :number, reference :reference. Thank you! Here is your order:', [...$with, 'amount' => $bold('paid'), 'reference' => EmailSentence::code($shown['reference'])])
                : __('We have received your payment of :amount for your order :number. Thank you! Here is your order:', [...$with, 'amount' => $bold('paid')]),
            EcommerceOrderEmail::PAYMENT_FAILED   => __('We could not confirm your payment for your order :number, placed on :date: it is still waiting to be paid. Here is your order:', $with),
            EcommerceOrderEmail::ORDER_CANCELLED  => __('Your order :number, placed on :date, is cancelled. Here is what it was:', $with),
            EcommerceOrderEmail::PAYMENT_LINK     => __('You can pay :amount for your order :number, placed on :date, through the link below until :until. Here is your order:', [...$with, 'amount' => $bold('asked'), 'until' => $shown['until']]),
            EcommerceOrderEmail::ORDER_SHIPPED    => $shown['rest']
                ? __('Part of your order :number is on its way - the rest follows. Here is what was sent:', $with)
                : __('Your order :number is on its way. Here is what was sent:', $with),
            EcommerceOrderEmail::ORDER_READY      => __('Your order :number is ready to collect at :place. Here is what you ordered:', [...$with, 'place' => $bold('place')]),
            EcommerceOrderEmail::ORDER_DELIVERED  => $order->delivery === EcommerceOrder::PICKUP
                ? __('You collected your order :number on :date. Thank you for shopping with us! Here is what you collected:', [...$with, 'date' => $shown['completed_on']])
                : __('Your order :number was delivered on :date. Thank you for shopping with us! Here is what was delivered:', [...$with, 'date' => $shown['completed_on']]),
            EcommerceOrderEmail::DIGITAL_DELIVERED => __('Here is what we delivered from your order :number:', $with),
            EcommerceOrderEmail::SERVICE_PERFORMED => __('This service from your order :number was performed on :date:', [...$with, 'date' => $shown['performed_on']]),
            EcommerceOrderEmail::GIFT_CARDS_DELIVERED => ($shown['cards'] ?? 1) > 1
                ? __('Your gift cards from your order :number are ready to use:', $with)
                : __('Your gift card from your order :number is ready to use:', $with),
            default                               => __('Thank you for your order :number, placed on :date. Here is what we have:', $with),
        };
    }

    /** What the button of an e-mail of $kind says: its link is the order's own page, a payment link's, a parcel's tracking or the invoice's. */
    public function button(string $kind): string
    {
        return match ($kind) {
            EcommerceOrderEmail::ORDER_RECEIVED => __('See your order'),
            EcommerceOrderEmail::PAYMENT_LINK   => __('Pay for your order'),
            EcommerceOrderEmail::ORDER_SHIPPED  => __('Track your parcel'),
            default                             => __('See your invoice'),
        };
    }
}
