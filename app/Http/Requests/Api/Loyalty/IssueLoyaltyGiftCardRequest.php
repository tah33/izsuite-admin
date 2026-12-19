<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyGiftCard;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase H1a: a gift card issued - its value, active or to be made active later, its last day, customer and notes. */
class IssueLoyaltyGiftCardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'value'      => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.LoyaltyGiftCard::MAX_VALUE],
            'status'     => ['required', Rule::in(LoyaltyGiftCard::ISSUED_AS)],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'contact_id' => ['nullable', 'integer'],
            'notes'      => ['nullable', 'string', 'max:'.LoyaltyGiftCard::MAX_NOTES],
        ];
    }

    public function messages(): array
    {
        return [
            'value.required'         => 'Say what it is worth.',
            'value.numeric'          => 'Its value is an amount.',
            'value.decimal'          => 'Its value has at most two decimal places.',
            'value.gt'               => 'It is worth more than nothing.',
            'value.max'              => 'A gift card holds at most :max.',
            'status.required'        => 'Issue it active, or inactive to make active later.',
            'status.in'              => 'Issue it active, or inactive to make active later.',
            'expires_on.date_format' => 'Its last day is a date.',
        ];
    }
}
