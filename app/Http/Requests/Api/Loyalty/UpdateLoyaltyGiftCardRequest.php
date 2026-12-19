<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyGiftCard;
use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase H1a: a gift card's last day, customer and notes - its value changes only by adjusting it. */
class UpdateLoyaltyGiftCardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'expires_on' => ['present', 'nullable', 'date_format:Y-m-d'],
            'contact_id' => ['present', 'nullable', 'integer'],
            'notes'      => ['present', 'nullable', 'string', 'max:'.LoyaltyGiftCard::MAX_NOTES],
        ];
    }

    public function messages(): array
    {
        return [
            'expires_on.date_format' => 'Its last day is a date.',
        ];
    }
}
