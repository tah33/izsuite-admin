<?php

namespace App\Http\Requests\Api\Loyalty;

use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase G4a: the reward a member redeems. */
class RedeemLoyaltyRewardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['reward_id' => ['required', 'integer']];
    }

    public function messages(): array
    {
        return ['reward_id.required' => 'Choose the reward.'];
    }
}
