<?php

namespace App\Http\Requests\Api\Ecommerce;

use Illuminate\Foundation\Http\FormRequest;

/**
 * What a refund of an online order would credit (Doc 19 Phase I2a), worked
 * out as its form is filled in: each of the order's invoice lines asked, by
 * its id, with how many and the price each. Their limits are the credit
 * note's, checked as the refund is made.
 */
class QuoteEcommerceRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'lines'              => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.line'       => ['required', 'integer', 'distinct'],
            'lines.*.quantity'   => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ];
    }

    public function messages(): array
    {
        return [
            'lines.required'            => 'Choose what to refund.',
            'lines.min'                 => 'Choose what to refund.',
            'lines.*.line.distinct'     => 'Refund each line once.',
            'lines.*.quantity.required' => 'Give how many.',
            'lines.*.quantity.gt'       => 'Give how many.',
            'lines.*.unit_price.min'    => 'Give a price of zero or more.',
        ];
    }
}
