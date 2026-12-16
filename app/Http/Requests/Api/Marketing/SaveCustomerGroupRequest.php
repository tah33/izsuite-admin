<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\CustomerGroup;
use Illuminate\Foundation\Http\FormRequest;

/** A customer group's name and description (Doc 21 Phase B1); the name is unique among the business's groups, whatever its case. */
class SaveCustomerGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'        => ['required', 'string', 'max:'.CustomerGroup::MAX_NAME],
            'description' => ['nullable', 'string', 'max:'.CustomerGroup::MAX_DESCRIPTION],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Give the group a name.',
            'name.max'      => 'A group\'s name can be at most :max characters.',
            'description.max' => 'A description can be at most :max characters.',
        ];
    }
}
