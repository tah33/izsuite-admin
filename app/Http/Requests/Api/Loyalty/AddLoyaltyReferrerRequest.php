<?php

namespace App\Http\Requests\Api\Loyalty;

use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase H3a: a referrer's own code made by the business - for one of its customers. */
class AddLoyaltyReferrerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'contact_id' => ['required', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'contact_id.required' => 'Choose the customer.',
        ];
    }
}
