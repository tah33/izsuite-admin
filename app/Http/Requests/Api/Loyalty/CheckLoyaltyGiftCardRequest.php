<?php

namespace App\Http\Requests\Api\Loyalty;

use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase H1a: a gift card's code, to see what is left on it. */
class CheckLoyaltyGiftCardRequest extends FormRequest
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
