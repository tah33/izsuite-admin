<?php

namespace App\Http\Requests\Api\Sales;

use Illuminate\Foundation\Http\FormRequest;

class ReverseSalesPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Why a payment or refund was reversed - optional - and (Doc 20 Phase G3b)
     * whether a payment on a subscription's invoice failed: then why is
     * needed, as its customer is e-mailed it.
     */
    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:500', 'required_if_accepted:failed'],
            'failed' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required_if_accepted' => 'Say why, for the customer: they are e-mailed it.',
        ];
    }
}
