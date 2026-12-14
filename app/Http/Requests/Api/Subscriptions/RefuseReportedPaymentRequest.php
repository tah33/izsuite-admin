<?php

namespace App\Http\Requests\Api\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;

/** A payment reported through a subscription invoice's link, marked not received (Doc 20 Phase G3a): why, as its customer is told. */
class RefuseReportedPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Say why, for the customer: they are e-mailed it.',
            'reason.max'      => 'Keep it to 500 characters.',
        ];
    }
}
