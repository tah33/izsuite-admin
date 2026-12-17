<?php

namespace App\Http\Requests\Api\Imports;

use Illuminate\Foundation\Http\FormRequest;

class MapImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Which column fills which field: field key => the column's number,
     * counting from 0, or null for none. The rest - every required field
     * matched, a column used once - is ImportService's to check.
     */
    public function rules(): array
    {
        return [
            'mapping'   => ['required', 'array'],
            'mapping.*' => ['nullable', 'integer', 'min:0'],
            // Doc 21 Phase B4a: a marketing contact import's purpose and where its list came from.
            'options'             => ['sometimes', 'array'],
            'options.purpose_id'  => ['nullable', 'integer'],
            'options.list_source' => ['nullable', 'string', 'max:150'],
            // Phase C4a: the importer confirms the list's people agreed - not a bought one (21.18).
            'options.consent_confirmed' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'mapping.required' => 'Match the file\'s columns to fields.',
            'mapping.*.integer' => 'Choose one of the file\'s columns.',
            'mapping.*.min'     => 'Choose one of the file\'s columns.',
            'options.array'               => 'Choose the import\'s options.',
            'options.purpose_id.integer'  => 'Choose one of the consent purposes switched on in Settings.',
            'options.list_source.string'  => 'Say where the list came from.',
            'options.list_source.max'     => 'Say where the list came from in up to :max characters.',
            'options.consent_confirmed.boolean' => 'Confirm the people on it agreed to hear from you.',
        ];
    }
}
