<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyEarningRule;
use App\Models\User\LoyaltyProgramme;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Doc 21 Phase F1a: a loyalty programme added, or changed - each field
 * given: its name and what its points are called; its first and last days;
 * every location or some, every customer or some customer groups, and its
 * sales channels; points for every so much spent, its earning rules and
 * exclusions, what eligible sales value leaves out; its return period and
 * expiry; what points are worth redeemed; its terms. What it names is
 * checked as the business's own, and the user's, by LoyaltyProgrammeParts.
 */
class SaveLoyaltyProgrammeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $points   = ['integer', 'min:1', 'max:'.LoyaltyProgramme::MAX_POINTS];
        $amount   = ['numeric', 'min:0.01', 'max:'.LoyaltyProgramme::MAX_AMOUNT, 'decimal:0,2'];

        return [
            'name'                        => [$creating ? 'required' : 'sometimes', 'string', 'max:'.LoyaltyProgramme::MAX_NAME],
            'points_name'                 => [$creating ? 'required' : 'sometimes', 'string', 'max:'.LoyaltyProgramme::MAX_POINTS_NAME],
            'starts_on'                   => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'ends_on'                     => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'all_locations'               => ['sometimes', 'boolean'],
            'location_ids'                => ['sometimes', 'array', 'max:500'],
            'location_ids.*'              => ['integer', 'distinct'],
            'channels'                    => ['sometimes', 'array', 'min:1'],
            'channels.*'                  => [Rule::in(array_keys(LoyaltyProgramme::CHANNELS)), 'distinct'],
            'all_customers'               => ['sometimes', 'boolean'],
            'group_ids'                   => ['sometimes', 'array', 'max:500'],
            'group_ids.*'                 => ['integer', 'distinct'],
            'earn_points'                 => ['nullable', 'required_with:earn_per', ...$points],
            'earn_per'                    => ['nullable', 'required_with:earn_points', ...$amount],
            'exclude_tax'                 => ['sometimes', 'boolean'],
            'exclude_shipping'            => ['sometimes', 'boolean'],
            'exclude_discounts'           => ['sometimes', 'boolean'],
            'exclude_gift_cards'          => ['sometimes', 'boolean'],
            'return_days'                 => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.LoyaltyProgramme::MAX_RETURN_DAYS],
            'expiry_months'               => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.LoyaltyProgramme::MAX_EXPIRY_MONTHS],
            'notify_tier_changes'         => ['sometimes', 'boolean'],
            'redeem_points'               => ['nullable', 'required_with:redeem_value', ...$points],
            'redeem_value'                => ['nullable', 'required_with:redeem_points', ...$amount],
            'redeem_minimum'              => ['sometimes', 'nullable', ...$points],
            'redeem_max_percent'          => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'terms'                       => ['sometimes', 'nullable', 'string', 'max:'.LoyaltyProgramme::MAX_TERMS],
            'rules'                       => ['sometimes', 'array', 'max:'.LoyaltyProgramme::MAX_RULES],
            'rules.*'                     => ['array'],
            'rules.*.kind'                => ['required', Rule::in(array_keys(LoyaltyEarningRule::KINDS))],
            'rules.*.item_id'             => ['nullable', 'required_if:rules.*.kind,'.LoyaltyEarningRule::ITEM, 'integer'],
            'rules.*.item_category_id'    => ['nullable', 'required_if:rules.*.kind,'.LoyaltyEarningRule::CATEGORY, 'integer'],
            'rules.*.item_brand_id'       => ['nullable', 'required_if:rules.*.kind,'.LoyaltyEarningRule::BRAND, 'integer'],
            'rules.*.min_quantity'        => ['nullable', 'required_if:rules.*.kind,'.LoyaltyEarningRule::QUANTITY, 'integer', 'min:2', 'max:'.LoyaltyEarningRule::MAX_QUANTITY],
            'rules.*.points'              => ['required', ...$points],
            'exclusions'                  => ['sometimes', 'array', 'max:'.LoyaltyProgramme::MAX_EXCLUSIONS],
            'exclusions.*'                => ['array'],
            'exclusions.*.item_id'        => ['nullable', 'integer'],
            'exclusions.*.item_category_id' => ['nullable', 'integer'],
            'exclusions.*.item_brand_id'  => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'                   => 'Give the programme a name.',
            'points_name.required'            => 'Say what its points are called.',
            'starts_on.date_format'           => 'Choose its first day.',
            'starts_on.after_or_equal'        => 'Choose its first day.',
            'starts_on.before'                => 'Choose its first day.',
            'ends_on.date_format'             => 'Choose its last day.',
            'ends_on.after_or_equal'          => 'Choose its last day.',
            'ends_on.before'                  => 'Choose its last day.',
            'channels.min'                    => 'Choose at least one sales channel.',
            'channels.*.in'                   => 'Choose among the sales channels listed.',
            'earn_points.required_with'       => 'Say how many points it earns for so much spent.',
            'earn_points.min'                 => 'Choose 1 to '.number_format(LoyaltyProgramme::MAX_POINTS).' points.',
            'earn_points.max'                 => 'Choose 1 to '.number_format(LoyaltyProgramme::MAX_POINTS).' points.',
            'earn_per.required_with'          => 'Say how much is spent for those points.',
            'earn_per.min'                    => 'Choose an amount above zero.',
            'earn_per.decimal'                => 'Use at most two decimal places.',
            'return_days.min'                 => 'Choose 1 to '.LoyaltyProgramme::MAX_RETURN_DAYS.' days, or none.',
            'return_days.max'                 => 'Choose 1 to '.LoyaltyProgramme::MAX_RETURN_DAYS.' days, or none.',
            'expiry_months.min'               => 'Choose 1 to '.LoyaltyProgramme::MAX_EXPIRY_MONTHS.' months, or never.',
            'expiry_months.max'               => 'Choose 1 to '.LoyaltyProgramme::MAX_EXPIRY_MONTHS.' months, or never.',
            'redeem_points.required_with'     => 'Say how many points are worth that much.',
            'redeem_value.required_with'      => 'Say what those points are worth.',
            'redeem_value.min'                => 'Choose an amount above zero.',
            'redeem_value.decimal'            => 'Use at most two decimal places.',
            'redeem_max_percent.min'          => 'Choose 1 to 100 percent, or none.',
            'redeem_max_percent.max'          => 'Choose 1 to 100 percent, or none.',
            'terms.max'                       => 'Keep its terms to '.number_format(LoyaltyProgramme::MAX_TERMS).' characters.',
            'rules.max'                       => 'Keep to '.LoyaltyProgramme::MAX_RULES.' rules.',
            'rules.*.kind.in'                 => 'Choose one of the rules listed.',
            'rules.*.item_id.required_if'     => 'Choose its item.',
            'rules.*.item_category_id.required_if' => 'Choose its category.',
            'rules.*.item_brand_id.required_if' => 'Choose its brand.',
            'rules.*.min_quantity.required_if' => 'Say how many units one sale needs.',
            'rules.*.min_quantity.min'        => 'Choose 2 units or more.',
            'rules.*.points.required'         => 'Say how many points it gives.',
            'rules.*.points.min'              => 'Choose 1 to '.number_format(LoyaltyProgramme::MAX_POINTS).' points.',
            'rules.*.points.max'              => 'Choose 1 to '.number_format(LoyaltyProgramme::MAX_POINTS).' points.',
            'exclusions.max'                  => 'Keep to '.LoyaltyProgramme::MAX_EXCLUSIONS.' exclusions.',
        ];
    }
}
