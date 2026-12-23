<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Services\Api\Ecommerce\StorefrontGiftCards;
use App\Support\Countries;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An order placed at a storefront's checkout (Doc 19 Phase D4): the
 * customer's details, the billing address - and a shipping address of its
 * own when it differs - the delivery or pickup and the payment chosen, the
 * payment's reference, a note, the terms accepted, marketing consent apart,
 * the total reviewed, and where the visit came from. StorefrontOrderPlacement
 * checks the rest against the store.
 */
class PlaceStoreOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $ownShipping = fn () => $this->input('delivery') === 'shipping' && ! $this->boolean('shipping_same', true);

        return [
            'customer'              => ['required', 'array'],
            'customer.name'         => ['required', 'string', 'max:150'],
            'customer.email'        => ['required', 'email', 'max:255'],
            'customer.phone'        => ['nullable', 'string', 'max:40'],
            'customer.company'      => ['nullable', 'string', 'max:150'],
            ...$this->address('billing', fn () => true),
            'shipping_same'         => ['sometimes', 'boolean'],
            ...$this->address('shipping', $ownShipping),
            'delivery'              => ['nullable', Rule::in(['shipping', 'pickup'])],
            'shipping_method_id'    => ['nullable', 'integer'],
            'pickup_point_id'       => ['nullable', 'integer'],
            'payment_method_id'     => ['nullable', 'integer'],
            'payment_reference'     => ['nullable', 'string', 'max:100'],
            'note'                  => ['nullable', 'string', 'max:1000'],
            'accept_terms'          => ['accepted'],
            'marketing'             => ['sometimes', 'boolean'],
            // Phase H1: a discount code, checked again as the order is placed.
            'discount_code'         => ['nullable', 'string', 'max:40'],
            // Doc 21 Phase G3e: the loyalty points the member signed in spends - checked again as the order is placed.
            'loyalty_points'        => ['nullable', 'integer', 'min:1', 'max:100000000'],
            // Doc 21 Phase H2e: the codes of the gift cards paying it, checked again as it is placed - and what checkout showed them leaving to pay.
            'gift_cards'            => ['nullable', 'array', 'max:'.StorefrontGiftCards::MAX_CARDS],
            'gift_cards.*'          => ['required', 'string', 'max:40'],
            // Doc 21 Phase H3a: a referrer's code, checked again as the order is placed - the order going on without it when it is not taken.
            'referral_code'         => ['nullable', 'string', 'max:40'],
            'expected_total'        => ['required', 'numeric'],
            'expected_to_pay'       => ['nullable', 'required_with:gift_cards', 'numeric'],
            'campaign'              => ['sometimes', 'nullable', 'array'],
            'campaign.source'       => ['nullable', 'string', 'max:100'],
            'campaign.medium'       => ['nullable', 'string', 'max:100'],
            'campaign.campaign'     => ['nullable', 'string', 'max:100'],
            'campaign.referrer'     => ['nullable', 'string', 'max:255'],
            // Doc 21 Phase D2a: the campaign e-mail whose link brought the visitor (21.17) - its tracking token.
            'campaign.izc'          => ['nullable', 'string', 'size:40', 'alpha_num'],
        ];
    }

    /** An address's fields under $side, needed when $needed says. */
    private function address(string $side, \Closure $needed): array
    {
        return [
            $side                   => [Rule::requiredIf($needed), 'nullable', 'array'],
            "{$side}.line1"         => [Rule::requiredIf($needed), 'nullable', 'string', 'max:200'],
            "{$side}.line2"         => ['nullable', 'string', 'max:200'],
            "{$side}.city"          => [Rule::requiredIf($needed), 'nullable', 'string', 'max:100'],
            "{$side}.region"        => ['nullable', 'string', 'max:100'],
            "{$side}.postal_code"   => ['nullable', 'string', 'max:20'],
            "{$side}.country"       => [Rule::requiredIf($needed), 'nullable', 'string', Rule::in(Countries::codes())],
        ];
    }

    public function messages(): array
    {
        return [
            'customer.name.required'  => __('Give your name.'),
            'customer.email.required' => __('Give your e-mail address: your order is sent to it.'),
            'customer.email.email'    => __('Give a valid e-mail address.'),
            'billing.line1.required'  => __('Give your address.'),
            'billing.city.required'   => __('Give your city.'),
            'billing.country.required' => __('Choose your country.'),
            'shipping.line1.required' => __('Give the address to deliver to.'),
            'shipping.city.required'  => __('Give its city.'),
            'shipping.country.required' => __('Choose its country.'),
            'billing.country.in'      => __('Choose among the listed countries.'),
            'shipping.country.in'     => __('Choose among the listed countries.'),
            'accept_terms.accepted'   => __('Accept the terms and the privacy policy to place your order.'),
            'expected_total.required' => __('Review your order before placing it.'),
            'expected_to_pay.required_with' => __('Review your order before placing it.'),
            'gift_cards.max'          => __('An order takes up to :max gift cards.', ['max' => StorefrontGiftCards::MAX_CARDS]),
        ];
    }
}
