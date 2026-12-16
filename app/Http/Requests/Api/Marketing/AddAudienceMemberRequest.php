<?php

namespace App\Http\Requests\Api\Marketing;

use Illuminate\Foundation\Http\FormRequest;

/** A contact put in a static audience (Doc 21 Phase B2a). */
class AddAudienceMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'contact_id' => ['required', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'contact_id.required' => 'Choose a contact to add.',
            'contact_id.integer'  => 'Choose one of your contacts.',
            'contact_id.min'      => 'Choose one of your contacts.',
        ];
    }
}
