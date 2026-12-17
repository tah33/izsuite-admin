<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\Audience;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * An audience added, or renamed and described anew (Doc 21 Phases B2a and
 * B2b). Added as static or dynamic - a dynamic one may come with its rules
 * (see SaveAudienceFiltersRequest); its type does not change after, and its
 * rules change on their own.
 */
class SaveAudienceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'        => ['required', 'string', 'max:'.Audience::MAX_NAME],
            'description' => ['nullable', 'string', 'max:'.Audience::MAX_DESCRIPTION],
            'type'        => ['sometimes', Rule::in(Audience::TYPES)],
            'filters'     => ['sometimes', 'nullable', 'array'],
            ...SaveAudienceFiltersRequest::filterRules($this->attributes->get('workspace'), 'filters'),
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'   => 'Give the audience a name.',
            'name.max'        => 'An audience\'s name can be at most :max characters.',
            'description.max' => 'A description can be at most :max characters.',
            'type.in'         => 'Choose static or dynamic.',
            ...SaveAudienceFiltersRequest::filterMessages('filters'),
        ];
    }

    public function after(): array
    {
        return [fn (Validator $validator) => SaveAudienceFiltersRequest::checkRanges($validator, 'filters')];
    }
}
