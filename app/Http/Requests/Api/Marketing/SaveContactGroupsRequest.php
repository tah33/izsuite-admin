<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\CustomerGroup;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The customer groups a contact is in (Doc 21 Phase B1): each one of the business's - none at all takes them out of every one. */
class SaveContactGroupsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $workspace = $this->attributes->get('workspace');

        return [
            'group_ids'   => ['present', 'array', 'max:100'],
            'group_ids.*' => ['integer', 'distinct', Rule::exists(CustomerGroup::class, 'id')->where('workspace_id', $workspace?->id)],
        ];
    }

    public function messages(): array
    {
        return [
            'group_ids.present'  => 'Choose the groups, or none.',
            'group_ids.*.exists' => 'Choose one of your customer groups.',
        ];
    }
}
