<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\Admin\Language;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Settings → Marketing, Loyalty and Engagement (Doc 21 Phase A1): each left empty is the business's own. */
class SaveMarketingSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sender_name'      => ['present', 'nullable', 'string', 'max:100'],
            'reply_to'         => ['present', 'nullable', 'email', 'max:255'],
            'default_language' => ['present', 'nullable', Rule::exists(Language::class, 'code')->where('is_active', true)],
            // Phase A2c: the Marketing Contact rules - kept as they are when not sent.
            'confirm_opt_in'   => ['sometimes', 'boolean'],
            // Phase C2a: whether campaigns wait for someone who may approve them - kept as it is when not sent.
            'campaign_approval' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'reply_to.email'          => 'Enter the e-mail address replies go to, or leave it empty for the business\'s own.',
            'default_language.exists' => 'Choose one of the languages izSuite offers.',
            'confirm_opt_in.boolean'  => 'Choose whether consent given online waits for the customer to confirm it.',
            'campaign_approval.boolean' => 'Choose whether campaigns wait for approval.',
        ];
    }
}
