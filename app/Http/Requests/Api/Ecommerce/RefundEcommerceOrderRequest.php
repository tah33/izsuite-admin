<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Services\Api\Ecommerce\EcommerceOrderRefunds;
use Illuminate\Validation\Rule;

/**
 * An online order refunded (Doc 19 Phase I2a): its invoice lines asked, as a
 * quote takes them; why, required; whether it is paid back by the order's
 * own method or kept as the customer's credit; and the received return it
 * refunds, when it comes from one.
 */
class RefundEcommerceOrderRequest extends QuoteEcommerceRefundRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'reason'    => ['required', 'string', 'max:500'],
            'back'      => ['required', Rule::in([EcommerceOrderRefunds::METHOD, EcommerceOrderRefunds::CREDIT])],
            'return_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'reason.required' => 'Say why: it is kept with the refund and its credit note.',
            'reason.max'      => 'Keep the reason to 500 characters.',
            'back.required'   => 'Choose how it goes back.',
            'back.in'         => 'Choose how it goes back.',
        ];
    }
}
