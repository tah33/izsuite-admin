<?php

namespace App\Http\Requests\Api\Loyalty;

use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase F2a: a customer made a member of a loyalty programme. */
class AddLoyaltyMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'programme_id' => ['required', 'integer', 'min:1'],
            'contact_id'   => ['required', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'programme_id.required' => 'Choose a programme.',
            'programme_id.*'        => 'Choose one of the programmes listed.',
            'contact_id.required'   => 'Choose a customer.',
            'contact_id.*'          => "Choose one of the business's customers.",
        ];
    }
}
