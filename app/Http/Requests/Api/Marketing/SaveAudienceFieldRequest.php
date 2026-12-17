<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\AudienceField;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * One of Settings' Audience fields added or changed (Doc 21 Phase B3b): its
 * name, its type - a choice with its options - and whether it is a sensitive
 * personal characteristic, with the lawful basis for using it, and switched
 * on. The name is the business's own whatever its case, and the type stays
 * once contacts have values in it (see AudienceFieldService).
 */
class SaveAudienceFieldRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'         => ['required', 'string', 'max:'.AudienceField::MAX_NAME],
            'type'         => ['required', Rule::in(AudienceField::TYPES)],
            'options'      => ['nullable', 'required_if:type,choice', 'prohibited_unless:type,choice', 'array', 'min:1', 'max:'.AudienceField::MAX_OPTIONS],
            'options.*'    => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'is_sensitive' => ['sometimes', 'boolean'],
            'lawful_basis' => ['nullable', 'string', 'max:'.AudienceField::MAX_LAWFUL_BASIS],
            'is_active'    => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'options.required_if'       => 'Give the choice its options, one to a line.',
            'options.min'               => 'Give the choice its options, one to a line.',
            'options.max'               => 'A choice has up to '.AudienceField::MAX_OPTIONS.' options.',
            'options.prohibited_unless' => 'Only a choice has options.',
            'options.*.max'             => 'Keep each option to 100 characters.',
            'options.*.distinct'        => 'Name each option once.',
        ];
    }
}
