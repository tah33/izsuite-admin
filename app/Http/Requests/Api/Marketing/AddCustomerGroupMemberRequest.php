<?php

namespace App\Http\Requests\Api\Marketing;

use Illuminate\Foundation\Http\FormRequest;

/** A contact put in a customer group (Doc 21 Phase B1): one of the business's, not merged into another. */
class AddCustomerGroupMemberRequest extends FormRequest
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
        ];
    }
}
