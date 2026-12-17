<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\MarketingCampaign;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What a campaign's responses make in CRM (Doc 21 Phase D3a): nothing, a lead
 * or a follow-up activity - and for whom. The person is checked as one who
 * may have it by MarketingCampaignFollowUps.
 */
class SaveMarketingFollowUpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'action'  => ['present', 'nullable', Rule::in(MarketingCampaign::FOLLOW_UPS)],
            'user_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'action.present'  => 'Choose what its responses make in CRM.',
            'action.in'       => 'Choose one of the follow-ups listed.',
            'user_id.integer' => 'Choose one of the people listed.',
        ];
    }
}
