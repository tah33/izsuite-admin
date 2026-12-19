<?php

namespace App\Http\Requests\Api\Loyalty;

use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase H1a: a page of a gift card's history. */
class ListLoyaltyGiftCardEntriesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
