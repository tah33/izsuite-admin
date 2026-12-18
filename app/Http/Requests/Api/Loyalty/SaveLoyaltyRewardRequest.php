<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\LoyaltyReward;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Doc 21 Phase G4a: a loyalty programme's reward as its form sends it - its
 * name and description, the points it takes, what it gives - a percentage
 * with its most, an amount, free shipping, a free item or a benefit - the
 * least its code's sale comes to, the days its code lasts, and its status.
 */
class SaveLoyaltyRewardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $kind = $this->input('kind');

        return [
            'name'         => ['required', 'string', 'max:'.LoyaltyReward::MAX_NAME],
            'description'  => ['nullable', 'string', 'max:'.LoyaltyReward::MAX_DESCRIPTION],
            'points'       => ['required', 'integer', 'min:1', 'max:'.LoyaltyProgramme::MAX_POINTS],
            'kind'         => ['required', Rule::in(LoyaltyReward::KINDS)],
            'value'        => in_array($kind, [LoyaltyReward::PERCENTAGE, LoyaltyReward::AMOUNT], true)
                ? ['required', 'numeric', 'decimal:0,2', 'gt:0', $kind === LoyaltyReward::PERCENTAGE ? 'max:100' : 'max:'.LoyaltyCoupon::MAX_AMOUNT]
                : ['nullable'],
            'max_discount' => ['exclude_unless:kind,'.LoyaltyReward::PERCENTAGE, 'nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.LoyaltyCoupon::MAX_AMOUNT],
            'item_id'      => ['exclude_unless:kind,'.LoyaltyReward::FREE_ITEM, 'required', 'integer'],
            'minimum'      => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.LoyaltyCoupon::MAX_AMOUNT],
            'valid_days'   => ['nullable', 'integer', 'min:1', 'max:'.LoyaltyReward::MAX_DAYS],
            'status'       => ['required', Rule::in(LoyaltyReward::STATUSES)],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'    => 'Give it a name.',
            'points.required'  => 'Say how many points it takes.',
            'points.min'       => 'It takes one point at least.',
            'value.required'   => 'Say what it takes off.',
            'value.gt'         => 'Take off more than nothing.',
            'value.max'        => $this->input('kind') === LoyaltyReward::PERCENTAGE ? 'Take off 100% at most.' : 'Take off less.',
            'max_discount.gt'  => 'Give a most above nothing, or none.',
            'item_id.required' => 'Choose the item it gives.',
        ];
    }

    public function attributes(): array
    {
        return ['valid_days' => "days its code lasts", 'max_discount' => 'most', 'minimum' => 'least the sale comes to'];
    }
}
