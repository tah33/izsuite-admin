<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyReferralCode;
use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase H3a: a referrer blocked, and why - they refer no one more. */
class BlockLoyaltyReferrerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:'.LoyaltyReferralCode::MAX_REASON],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Say why: it is kept with the code.',
        ];
    }
}
