<?php

namespace App\Http\Requests\Api\Marketing;

use App\Services\Api\Marketing\MarketingCampaignSending;
use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase C3a: a campaign's e-mail tried on up to five members of the business, in a language of its template. */
class TestMarketingCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'member_ids'   => ['required', 'array', 'min:1', 'max:'.MarketingCampaignSending::MAX_TESTERS],
            'member_ids.*' => ['integer', 'distinct'],
            'language'     => ['nullable', 'string', 'max:10'],
        ];
    }

    public function messages(): array
    {
        return [
            'member_ids.required' => 'Choose whom to send the test to.',
            'member_ids.min'      => 'Choose whom to send the test to.',
            'member_ids.max'      => 'A test goes to at most '.MarketingCampaignSending::MAX_TESTERS.' members.',
        ];
    }
}
