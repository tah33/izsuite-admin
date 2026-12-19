<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyGiftCard;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase H1a: a page of gift cards, by number, customer or last four, and by where they stand today. */
class ListLoyaltyGiftCardsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(LoyaltyGiftCard::STATES)],
            'page'   => ['nullable', 'integer', 'min:1'],
        ];
    }
}
