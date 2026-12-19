<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase H1a: an amount added to a gift card's balance - or, with a minus, taken off - and why. */
class AdjustLoyaltyGiftCardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $max = LoyaltyGiftCard::MAX_VALUE;

        return [
            'amount' => [
                'required', 'numeric', 'decimal:0,2', "min:-{$max}", "max:{$max}",
                function (string $attribute, mixed $value, Closure $fail) {
                    if (is_numeric($value) && (float) $value === 0.0) {
                        $fail('Give an amount to add - or, with a minus, to take off.');
                    }
                },
            ],
            'reason' => ['required', 'string', 'max:'.LoyaltyGiftCardEntry::MAX_REASON],
        ];
    }

    public function messages(): array
    {
        return [
            'amount.required' => 'Give an amount to add - or, with a minus, to take off.',
            'amount.numeric'  => 'Give an amount to add - or, with a minus, to take off.',
            'amount.decimal'  => 'It has at most two decimal places.',
            'reason.required' => 'Say why.',
        ];
    }
}
