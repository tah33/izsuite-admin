<?php

namespace App\Http\Requests\Api\Pos;

use Illuminate\Foundation\Http\FormRequest;

/** Another payment for a sale waiting for its payment (Doc 18 section 18.16): each a method of the register's, its amount, what was handed over and its reference. */
class TakePosPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'payments'             => ['required', 'array', 'min:1', 'max:10'],
            'payments.*.method_id' => ['required', 'integer'],
            'payments.*.amount'    => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999.99'],
            'payments.*.tendered'  => ['nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999.99'],
            'payments.*.reference' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'payments.required'    => 'Choose how it is paid.',
            'payments.max'         => 'A sale takes up to 10 payments.',
            'payments.*.amount.gt' => 'A payment pays more than 0.',
        ];
    }
}
