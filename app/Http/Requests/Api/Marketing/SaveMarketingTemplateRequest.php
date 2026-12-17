<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\Admin\Language;
use App\Models\User\MarketingTemplate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An e-mail template added - with its first language's subject, message and
 * fallbacks - or its name, status and sender changed (Doc 21 Phase C1a). A
 * language's later versions come through SaveMarketingTemplateLanguageRequest.
 */
class SaveMarketingTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'name'        => ['required', 'string', 'max:'.MarketingTemplate::MAX_NAME],
            'status'      => ['sometimes', Rule::in(MarketingTemplate::STATUSES)],
            'sender_name' => ['nullable', 'string', 'max:'.MarketingTemplate::MAX_SENDER],
            'reply_to'    => ['nullable', 'string', 'email', 'max:255'],
        ];

        if (! $this->isMethod('post')) {
            return $rules;
        }

        return [
            ...$rules,
            'default_language' => ['required', 'string', Rule::exists(Language::class, 'code')->where('is_active', true)],
            ...SaveMarketingTemplateLanguageRequest::writtenRules(),
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'             => 'Give the template a name.',
            'name.max'                  => 'A template\'s name can be at most :max characters.',
            'status.in'                 => 'Choose Draft, Active or Inactive.',
            'sender_name.max'           => 'The sender\'s name can be at most :max characters.',
            'reply_to.email'            => 'Enter an e-mail address replies go to.',
            'reply_to.max'              => 'The reply-to address can be at most :max characters.',
            'default_language.required' => 'Choose the language it is written in.',
            'default_language.exists'   => 'Choose one of the languages izSuite offers.',
            ...SaveMarketingTemplateLanguageRequest::writtenMessages(),
        ];
    }
}
