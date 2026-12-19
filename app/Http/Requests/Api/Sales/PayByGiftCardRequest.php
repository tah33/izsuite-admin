<?php

namespace App\Http\Requests\Api\Sales;

use App\Models\User\LoyaltyGiftCard;
use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase H2a: an invoice paid by a gift card - its code, as the customer gives it, and what it pays. */
class PayByGiftCardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code'   => ['required', 'string', 'max:40'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.LoyaltyGiftCard::MAX_VALUE],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required'   => "Enter the gift card's code.",
            'amount.required' => 'Say how much it pays.',
            'amount.numeric'  => 'Give the amount as a number.',
            'amount.decimal'  => 'The amount has at most two decimal places.',
            'amount.gt'       => 'It pays more than nothing.',
        ];
    }
}
