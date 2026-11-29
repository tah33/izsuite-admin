<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Models\User\EcommerceReturn;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An approved return received (Doc 19 Phase I1b): the day it came, each of
 * its products by its return line with its condition, and a note for the
 * business alone. The day's bounds are EcommerceReturnService's to check.
 */
class ReceiveEcommerceReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'received_on'       => ['required', 'date_format:Y-m-d'],
            'lines'             => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.id'        => ['required', 'integer'],
            'lines.*.condition' => ['required', Rule::in(EcommerceReturn::CONDITIONS)],
            'note'              => ['nullable', 'string', 'max:'.EcommerceReturn::MAX_TEXT],
        ];
    }

    public function messages(): array
    {
        return [
            'received_on.required'       => 'Give the day it came.',
            'received_on.date_format'    => 'Give the day it came.',
            'lines.required'             => "Give each product's condition.",
            'lines.*.condition.required' => 'Give its condition.',
            'lines.*.condition.in'       => 'Give its condition.',
            'note.max'                   => 'Keep the note to 2000 characters.',
        ];
    }
}
