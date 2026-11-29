<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Services\Api\Ecommerce\EcommerceOrderRefunds;
use Illuminate\Validation\Rule;

/**
 * An online order refunded (Doc 19 Phase I2a): its invoice lines asked, as a
 * quote takes them; why, required; whether it is paid back by the order's
 * own method or kept as the customer's credit - or (Phase I2b) paid back by
 * another of the store's methods, with why; and the received return it
 * refunds, when it comes from one.
 */
class RefundEcommerceOrderRequest extends QuoteEcommerceRefundRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'reason'            => ['required', 'string', 'max:500'],
            'back'              => ['required', Rule::in([EcommerceOrderRefunds::METHOD, EcommerceOrderRefunds::OTHER, EcommerceOrderRefunds::CREDIT])],
            'payment_method_id' => ['nullable', 'required_if:back,'.EcommerceOrderRefunds::OTHER, 'integer'],
            'method_reason'     => ['nullable', 'required_if:back,'.EcommerceOrderRefunds::OTHER, 'string', 'max:500'],
            'return_id'         => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'reason.required'               => 'Say why: it is kept with the refund and its credit note.',
            'reason.max'                    => 'Keep the reason to 500 characters.',
            'back.required'                 => 'Choose how it goes back.',
            'back.in'                       => 'Choose how it goes back.',
            'payment_method_id.required_if' => 'Choose the method it goes back by.',
            'method_reason.required_if'     => 'Say why it goes back this way.',
            'method_reason.max'             => 'Keep it to 500 characters.',
        ];
    }
}
