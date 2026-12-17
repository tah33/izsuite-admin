<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\MarketingCampaign;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A campaign added as a draft, or changed (Doc 21 Phase C2a): its name,
 * scope, audience, consent purpose and template, and its objective, tags and
 * notes. What it uses is checked as the business's own by
 * MarketingCampaignService; a change only sends what changes.
 */
class SaveMarketingCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'               => [$this->isMethod('post') ? 'required' : 'sometimes', 'string', 'max:'.MarketingCampaign::MAX_NAME],
            'location_id'        => ['nullable', 'integer'],
            'audience_id'        => ['nullable', 'integer'],
            'consent_purpose_id' => ['nullable', 'integer'],
            'template_id'        => ['nullable', 'integer'],
            'objective'          => ['nullable', Rule::in(array_keys(MarketingCampaign::OBJECTIVES))],
            'tags'               => ['nullable', 'array', 'max:'.MarketingCampaign::MAX_TAGS],
            'tags.*'             => ['nullable', 'string', 'max:'.MarketingCampaign::MAX_TAG],
            'notes'              => ['nullable', 'string', 'max:'.MarketingCampaign::MAX_NOTES],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'      => 'Give the campaign a name.',
            'name.max'           => 'A campaign\'s name can be at most :max characters.',
            '*.integer'          => 'Choose one from the list.',
            'objective.in'       => 'Choose one of the objectives listed.',
            'tags.max'           => 'A campaign can have at most :max tags.',
            'tags.*.max'         => 'A tag can be at most :max characters.',
            'notes.max'          => 'Notes can be at most :max characters.',
        ];
    }
}
