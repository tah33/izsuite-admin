<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\Admin\Language;
use App\Models\User\MarketingTemplateVersion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A language of an e-mail template written (Doc 21 Phase C1a) - the
 * language in the address, one izSuite offers: its subject, its message and
 * the text each variable falls back on. Saved as its next version.
 */
class SaveMarketingTemplateLanguageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['language' => $this->route('language')]);
    }

    public function rules(): array
    {
        return [
            'language' => ['required', 'string', Rule::exists(Language::class, 'code')->where('is_active', true)],
            ...self::writtenRules(),
        ];
    }

    public function messages(): array
    {
        return [
            'language.exists' => 'Choose one of the languages izSuite offers.',
            ...self::writtenMessages(),
        ];
    }

    /** A language's subject, message and fallbacks, as a new template's first language is checked too. */
    public static function writtenRules(bool $required = true): array
    {
        $needed = $required ? 'required' : 'required_with:content';

        return [
            'subject'     => [$needed, 'string', 'max:'.MarketingTemplateVersion::MAX_SUBJECT],
            'content'     => [$required ? 'required' : 'nullable', 'string', 'max:'.MarketingTemplateVersion::MAX_CONTENT],
            'fallbacks'   => ['nullable', 'array'],
            'fallbacks.*' => ['nullable', 'string', 'max:'.MarketingTemplateVersion::MAX_FALLBACK],
        ];
    }

    public static function writtenMessages(): array
    {
        return [
            'subject.required'      => 'Write the subject.',
            'subject.required_with' => 'Write the subject.',
            'subject.max'           => 'A subject can be at most :max characters.',
            'content.required'      => 'Write the message.',
            'content.max'           => 'The message is too long: at most :max characters.',
            'fallbacks.array'       => 'Give each variable\'s fallback as text.',
            'fallbacks.*.string'    => 'A fallback is text.',
            'fallbacks.*.max'       => 'A fallback can be at most :max characters.',
        ];
    }
}
