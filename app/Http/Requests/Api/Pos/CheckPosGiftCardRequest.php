<?php

namespace App\Http\Requests\Api\Pos;

use Illuminate\Foundation\Http\FormRequest;

/** A gift card's balance checked at the register (Doc 21 Phase H2c): its code, as the customer gives it. */
class CheckPosGiftCardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:40'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => "Enter the gift card's code.",
        ];
    }
}
