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
            // Phase D1: what is tracked (21.16), and the attribution period (21.17) - each kept as it is when not sent.
            'track_opens'       => ['sometimes', 'boolean'],
            'track_clicks'      => ['sometimes', 'boolean'],
            'attribution_days'  => ['sometimes', 'integer', 'min:1', 'max:90'],
        ];
    }

    public function messages(): array
    {
        return [
            'reply_to.email'          => 'Enter the e-mail address replies go to, or leave it empty for the business\'s own.',
            'default_language.exists' => 'Choose one of the languages izSuite offers.',
            'confirm_opt_in.boolean'  => 'Choose whether consent given online waits for the customer to confirm it.',
            'campaign_approval.boolean' => 'Choose whether campaigns wait for approval.',
            'track_opens.boolean'       => 'Choose whether opens are tracked.',
            'track_clicks.boolean'      => 'Choose whether link clicks are tracked.',
            'attribution_days.integer'  => 'Enter the attribution period in whole days, from 1 to 90.',
            'attribution_days.min'      => 'Enter the attribution period in whole days, from 1 to 90.',
            'attribution_days.max'      => 'Enter the attribution period in whole days, from 1 to 90.',
        ];
    }
}
