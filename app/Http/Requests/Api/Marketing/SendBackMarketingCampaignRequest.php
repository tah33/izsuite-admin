<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\MarketingCampaign;
use Illuminate\Foundation\Http\FormRequest;

/** A campaign awaiting approval sent back to a draft (Doc 21 Phase C2a), with why - which its page shows. */
class SendBackMarketingCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:'.MarketingCampaign::MAX_REASON],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Say why it is sent back, so it can be put right.',
            'reason.max'      => 'The reason can be at most :max characters.',
        ];
    }
}
