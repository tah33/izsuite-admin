<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyReferralProgramme;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Doc 21 Phase H3a: a referral programme added or changed (21.28) - its name;
 * what the referrer and the new customer are each given (nothing, a code of
 * their own on a coupon's terms for so many days, or bonus points in a
 * loyalty programme); what qualifies a referral, its least purchase and
 * waiting period; its limits and days. The service checks it against the
 * business.
 */
class SaveLoyaltyReferralProgrammeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'name'               => ['required', 'string', 'max:'.LoyaltyReferralProgramme::MAX_NAME],
            'qualification'      => ['required', Rule::in(array_keys(LoyaltyReferralProgramme::QUALIFICATIONS))],
            'minimum_purchase'   => ['nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.LoyaltyReferralProgramme::MAX_AMOUNT],
            'waiting_days'       => ['required', 'integer', 'min:0', 'max:'.LoyaltyReferralProgramme::MAX_WAITING_DAYS],
            'per_referrer_limit' => ['nullable', 'integer', 'min:1', 'max:'.LoyaltyReferralProgramme::MAX_LIMIT],
            'total_limit'        => ['nullable', 'integer', 'min:1', 'max:'.LoyaltyReferralProgramme::MAX_LIMIT],
            'starts_on'          => ['nullable', 'date_format:Y-m-d'],
            'ends_on'            => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ];

        foreach (LoyaltyReferralProgramme::SIDES as $side) {
            $rules["{$side}_reward"]       = ['required', Rule::in(array_keys(LoyaltyReferralProgramme::REWARDS))];
            $rules["{$side}_coupon_id"]    = ['exclude_unless:'."{$side}_reward,".LoyaltyReferralProgramme::REWARD_COUPON, 'required', 'integer'];
            $rules["{$side}_valid_days"]   = ['exclude_unless:'."{$side}_reward,".LoyaltyReferralProgramme::REWARD_COUPON, 'required', 'integer', 'min:1', 'max:'.LoyaltyReferralProgramme::MAX_VALID_DAYS];
            $rules["{$side}_programme_id"] = ['exclude_unless:'."{$side}_reward,".LoyaltyReferralProgramme::REWARD_POINTS, 'required', 'integer'];
            $rules["{$side}_points"]       = ['exclude_unless:'."{$side}_reward,".LoyaltyReferralProgramme::REWARD_POINTS, 'required', 'integer', 'min:1', 'max:'.LoyaltyPointEntry::MAX_ADJUSTMENT];
        }

        return $rules;
    }

    public function messages(): array
    {
        $messages = [
            'name.required'               => 'Give it a name.',
            'qualification.in'            => 'Choose what qualifies a referral among those listed.',
            'minimum_purchase.gt'         => 'Leave it empty, or give an amount above zero.',
            'waiting_days.required'       => 'Say how many days to wait after the purchase is paid: 0 for none.',
            'waiting_days.max'            => 'Wait :max days at most.',
            'per_referrer_limit.min'      => 'Leave it empty for no limit, or allow at least 1.',
            'total_limit.min'             => 'Leave it empty for no limit, or allow at least 1.',
            'ends_on.after_or_equal'      => 'Its last day comes on or after its first.',
        ];

        foreach (LoyaltyReferralProgramme::SIDES as $side) {
            $messages += [
                "{$side}_reward.in"            => 'Choose nothing, a code of their own or bonus points.',
                "{$side}_coupon_id.required"   => 'Choose the coupon whose terms the code gives.',
                "{$side}_valid_days.required"  => 'Say how many days the code lasts.',
                "{$side}_valid_days.min"       => 'The code lasts at least 1 day.',
                "{$side}_valid_days.max"       => 'The code lasts :max days at most.',
                "{$side}_programme_id.required" => 'Choose the loyalty programme.',
                "{$side}_points.required"      => 'Say how many points it gives.',
                "{$side}_points.min"           => 'Give at least 1.',
                "{$side}_points.max"           => 'Give :max at most.',
            ];
        }

        return $messages;
    }
}
