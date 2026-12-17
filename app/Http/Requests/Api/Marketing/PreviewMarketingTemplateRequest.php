<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\Admin\Language;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An e-mail template's preview (Doc 21 Phase C1a): in one of its languages -
 * its first, if none given - for a contact of the business or sample values;
 * with what is being written, if given, else its latest version.
 */
class PreviewMarketingTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'language'   => ['nullable', 'string', Rule::exists(Language::class, 'code')->where('is_active', true)],
            'contact_id' => ['nullable', 'integer', 'min:1'],
            ...SaveMarketingTemplateLanguageRequest::writtenRules(false),
        ];
    }

    public function messages(): array
    {
        return [
            'language.exists' => 'Choose one of the languages izSuite offers.',
            ...SaveMarketingTemplateLanguageRequest::writtenMessages(),
        ];
    }
}
