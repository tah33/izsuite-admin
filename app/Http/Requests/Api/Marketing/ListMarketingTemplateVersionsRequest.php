<?php

namespace App\Http\Requests\Api\Marketing;

use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase C1a: a page of one language's versions of an e-mail template, newest first. */
class ListMarketingTemplateVersionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'language' => ['required', 'string', 'max:10'],
            'page'     => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'language.required' => 'Say which language\'s versions to list.',
        ];
    }
}
