<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyReferral;
use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase H3c: a referral ruled out, and why - no one is given anything for it. */
class RuleOutLoyaltyReferralRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:'.LoyaltyReferral::MAX_REASON],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Say why: it is kept with the referral.',
        ];
    }
}
