<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Services\Api\Ecommerce\StorefrontGiftCards;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What a checkout is worked out for (Doc 19 Phase D4), as its customer fills
 * it in: the address it is delivered to, the billing country, and the
 * delivery or pickup and the payment chosen so far - any of them yet to come.
 */
class QuoteStoreCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'address'             => ['sometimes', 'nullable', 'array'],
            'address.country'     => ['nullable', 'string', 'max:2'],
            'address.region'      => ['nullable', 'string', 'max:100'],
            'address.city'        => ['nullable', 'string', 'max:100'],
            'address.postal_code' => ['nullable', 'string', 'max:20'],
            'billing_country'     => ['nullable', 'string', 'max:2'],
            'delivery'            => ['nullable', Rule::in(['shipping', 'pickup'])],
            'shipping_method_id'  => ['nullable', 'integer'],
            'pickup_point_id'     => ['nullable', 'integer'],
            'payment_method_id'   => ['nullable', 'integer'],
            // Phase H1: a discount code, and the e-mail typed so far - for a code's uses by one customer.
            'discount_code'       => ['nullable', 'string', 'max:40'],
            // Doc 21 Phase G3e: the loyalty points the member signed in means to spend.
            'loyalty_points'      => ['nullable', 'integer', 'min:1', 'max:100000000'],
            // Doc 21 Phase H2e: the codes of the gift cards paying it, in the order given.
            'gift_cards'          => ['nullable', 'array', 'max:'.StorefrontGiftCards::MAX_CARDS],
            'gift_cards.*'        => ['required', 'string', 'max:40'],
            'email'               => ['nullable', 'string', 'max:255'],
            // Doc 21 Phase H3a: a referrer's code - typed, or kept from their link.
            'referral_code'       => ['nullable', 'string', 'max:40'],
            // Phase H3a: the name typed so far, and whether the customer ticked marketing by e-mail - for the cart's customer.
            'name'                => ['nullable', 'string', 'max:255'],
            'marketing'           => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'gift_cards.max' => __('An order takes up to :max gift cards.', ['max' => StorefrontGiftCards::MAX_CARDS]),
        ];
    }
}
