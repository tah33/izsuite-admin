<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyPointEntry;
use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase F3a: a member's tier set by a user - approved custom criteria among them - with a reason (21.25). */
class SetLoyaltyMemberTierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tier_id' => ['required', 'integer'],
            'reason'  => ['required', 'string', 'max:'.LoyaltyPointEntry::MAX_REASON],
        ];
    }

    public function messages(): array
    {
        return [
            'tier_id.required' => 'Choose the tier.',
            'tier_id.integer'  => 'Choose the tier.',
            'reason.required'  => 'Say why: it stays in their tier history.',
            'reason.max'       => 'Keep the reason to '.LoyaltyPointEntry::MAX_REASON.' characters.',
        ];
    }
}
