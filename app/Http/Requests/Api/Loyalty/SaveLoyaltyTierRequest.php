<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyTier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase F3a: a loyalty programme's tier, added or changed (21.25) - every field each time. */
class SaveLoyaltyTierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'level'         => ['required', 'integer', 'between:1,'.LoyaltyTier::MAX_LEVEL],
            'name'          => ['required', 'string', 'max:'.LoyaltyTier::MAX_NAME],
            'basis'         => ['required', 'string', Rule::in(array_keys(LoyaltyTier::BASES))],
            'threshold'     => ['nullable', 'required_unless:basis,'.LoyaltyTier::CUSTOM, 'numeric', 'decimal:0,2', 'min:0', 'max:'.LoyaltyTier::MAX_THRESHOLD],
            'period_months' => ['nullable', 'integer', 'between:1,'.LoyaltyTier::MAX_PERIOD_MONTHS],
            'multiplier'    => ['required', 'numeric', 'decimal:0,2', 'between:1,'.LoyaltyTier::MAX_MULTIPLIER],
            'upgrade'       => ['required', 'string', Rule::in(array_keys(LoyaltyTier::UPGRADES))],
            'downgrade'     => ['required', 'string', Rule::in(array_keys(LoyaltyTier::DOWNGRADES))],
            'grace_days'    => ['nullable', 'integer', 'between:0,'.LoyaltyTier::MAX_GRACE_DAYS],
            'benefits'      => ['nullable', 'string', 'max:'.LoyaltyTier::MAX_BENEFITS],
            'status'        => ['required', 'string', Rule::in(LoyaltyTier::STATUSES)],
        ];
    }

    public function messages(): array
    {
        return [
            'level.required'            => 'Choose its level.',
            'level.between'             => 'Choose a level from 1 to '.LoyaltyTier::MAX_LEVEL.'.',
            'name.required'             => 'Give the tier a name.',
            'name.max'                  => 'Keep the name to '.LoyaltyTier::MAX_NAME.' characters.',
            'basis.required'            => 'Choose what qualifies a member for it.',
            'basis.in'                  => 'Choose what qualifies a member for it.',
            'threshold.required_unless' => 'Say how much qualifies a member for it.',
            'threshold.numeric'         => 'Use a number.',
            'threshold.decimal'         => 'Use two decimal places at most.',
            'threshold.min'             => 'Use none or more.',
            'threshold.max'             => 'Use '.number_format(LoyaltyTier::MAX_THRESHOLD).' at most.',
            'period_months.integer'     => 'Use whole months.',
            'period_months.between'     => 'Measure over 1 to '.LoyaltyTier::MAX_PERIOD_MONTHS.' months - or leave it empty, since they joined.',
            'multiplier.required'       => 'Say what its members\' points are multiplied by - 1 for none.',
            'multiplier.numeric'        => 'Use a number.',
            'multiplier.decimal'        => 'Use two decimal places at most.',
            'multiplier.between'        => 'Use a multiplier from 1 to '.LoyaltyTier::MAX_MULTIPLIER.'.',
            'upgrade.required'          => 'Choose when members reach it.',
            'upgrade.in'                => 'Choose when members reach it.',
            'downgrade.required'        => 'Choose when members lose it.',
            'downgrade.in'              => 'Choose when members lose it.',
            'grace_days.integer'        => 'Use whole days.',
            'grace_days.between'        => 'Use 0 to '.LoyaltyTier::MAX_GRACE_DAYS.' days.',
            'benefits.max'              => 'Keep its benefits to '.number_format(LoyaltyTier::MAX_BENEFITS).' characters.',
            'status.required'           => 'Choose whether it is active.',
            'status.in'                 => 'Choose whether it is active.',
        ];
    }
}
