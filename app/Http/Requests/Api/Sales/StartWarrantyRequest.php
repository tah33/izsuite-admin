<?php

namespace App\Http\Requests\Api\Sales;

use Illuminate\Foundation\Http\FormRequest;

class StartWarrantyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** The day the warranty starts - empty to take it off again - and, on a combo's line, which component's (Doc 04 section 15). */
    public function rules(): array
    {
        return [
            'activated_on' => ['present', 'nullable', 'date_format:Y-m-d'],
            'part'         => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function attributes(): array
    {
        return ['activated_on' => 'activation date'];
    }
}
