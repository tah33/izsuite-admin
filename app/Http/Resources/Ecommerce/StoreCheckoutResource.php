<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommercePaymentMethod;
use App\Models\User\PickupPoint;
use App\Support\AddressFormat;
use App\Support\Countries;
use App\Support\StoreLanguage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A cart at checkout (Doc 19 Phase D4), as StorefrontCheckout works it out:
 * its lines (StoreCartResource's), whether it has anything to deliver and the
 * countries the store delivers to; the shipping methods offered for the
 * address - each at its price as the store shows prices, none when quoted
 * after the order - the pickup points, and the ways to pay offered; what is
 * chosen among them; the totals; what checkout asks (guests, phone, note) -
 * and, from Phase E2, whether its customer is signed in, from Phase E3
 * whether they take marketing by e-mail already; and the store's terms and
 * privacy policy, when published. From Phase H1, the discount code given;
 * from Phase H2a, each discount taken; from Doc 21 Phase H2e, the gift cards
 * given and what is left to pay.
 */
class StoreCheckoutResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        ['quote' => $quote, 'storefront' => $storefront, 'settings' => $settings, 'policies' => $policies] = $this->resource;
        $terms = $quote['terms'];

        return [
            'cart'             => (new StoreCartResource(['read' => $quote['read'], 'terms' => $terms, 'token' => null]))->resolve($request),
            'needs_delivery'   => $quote['needs_delivery'],
            'countries'        => array_values(array_map(fn (string $code) => ['code' => $code, 'name' => StoreLanguage::country($code) ?? $code], $storefront->countries ?? [])),
            'shipping_methods' => array_map(fn (array $offer) => [
                'id'       => $offer['method']->id,
                'name'     => $offer['method']->name,
                'kind'     => $offer['method']->kind,
                'price'    => $offer['shown'],
                'days_min' => $offer['method']->days_min,
                'days_max' => $offer['method']->days_max,
            ], $quote['methods']),
            'pickup_points'    => $quote['points']->map(fn (PickupPoint $point) => [
                'id'           => $point->id,
                'name'         => $point->location->name,
                'address'      => implode(', ', AddressFormat::lines(Countries::addressFormat($point->location->country), [
                    'line1' => $point->location->address_line_1, 'line2' => $point->location->address_line_2, 'city' => $point->location->city,
                    'region' => $point->location->state, 'postal' => $point->location->postal_code, 'country' => StoreLanguage::country($point->location->country),
                ])) ?: null,
                'instructions' => $point->instructions,
                'ready_within' => $point->ready_within,
            ])->values(),
            'payment_methods'  => $quote['payments']->map(fn (EcommercePaymentMethod $method) => [
                'id'           => $method->id,
                'name'         => $method->name,
                'type'         => $method->type,
                'instructions' => $method->instructions,
                'reference'    => $method->reference,
            ])->values(),
            'chosen'           => [
                'delivery'           => $quote['delivery'],
                'shipping_method_id' => $quote['method']['method']->id ?? null,
                'pickup_point_id'    => $quote['point']?->id,
                'payment_method_id'  => $quote['payment']?->id,
            ],
            'totals'           => [...$quote['shown'], 'currency' => $terms['currency'], 'prices_include_tax' => $terms['with_tax'], 'quoted_shipping' => $quote['method'] !== null && $quote['method']['price'] === null],
            // Phase H1: the discount code given - its name once it applies (what it takes off is the totals' discount) - or why it does not.
            'discount'         => $quote['discount'] === null ? null : [
                'code'    => $quote['discount']['code'],
                'name'    => $quote['discount']['problem'] === null ? $quote['discount']['discount']->name : null,
                'problem' => $quote['discount']['problem'],
            ],
            // Phase H2a: the discounts taken - the code's and automatic ones - in the order taken, each by its name, a code's
            // with its code, and its share of the totals' discount.
            'discounts'        => array_map(fn (array $one) => ['name' => $one['discount']->name, 'code' => $one['discount']->code, 'off' => $one['shown']], $quote['discounts']),
            // Doc 21 Phase G3e: the loyalty points given - spent, with their share of the totals' discount, or why not - and those the member signed in has here.
            'points'           => isset($quote['spent']['amount']) ? ['points' => $quote['spent']['points'], 'off' => $quote['points_off']] : null,
            'points_refused'   => $quote['spent']['refused'] ?? null,
            'points_available' => $quote['points_available'],
            // Doc 21 Phase H2e: each gift card given, in the order given - its last four, what it pays and has left after, or why it
            // cannot pay - and what is left to pay once they have.
            'gift_cards'       => array_map(fn (array $row) => ['last4' => $row['last4'], 'amount' => $row['amount'], 'left' => $row['left'], 'problem' => $row['problem']], $quote['gift_cards']),
            'to_pay'           => $quote['to_pay'],
            // Doc 21 Phase H3a: the referral code given - what it gives and on what terms (Phase H3b), or why it is not taken.
            'referral'         => $this->resource['referral']['given'] ?? null,
            'checkout'         => [
                'guests' => (bool) $settings->guest_checkout, 'signed_in' => $this->resource['signed_in'] ?? false, 'phone' => $settings->checkout_phone, 'notes' => (bool) $settings->checkout_notes, 'open' => $this->resource['open'],
                'marketing' => $this->resource['marketing'] ?? null,
                // Doc 21 Phase H2f: whether the store takes gift cards - checkout's Gift Card field is offered while it does.
                'gift_cards' => $quote['gift_cards_taken'],
                // Doc 21 Phase H3b: whether checkout's Referral Code field is offered.
                'referrals'  => $this->resource['referral']['offered'] ?? false,
            ],
            'policies'         => $policies,
        ];
    }
}
