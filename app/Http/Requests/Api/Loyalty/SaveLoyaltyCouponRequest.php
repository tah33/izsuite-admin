<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyCoupon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Doc 21 Phase G1a: a coupon added or changed (21.26) - its name and code,
 * what it takes off, its days, channels, customers and items, the least
 * the sale comes to, its uses, whether it goes with other discounts, and
 * its status. The service checks it against the business.
 */
class SaveLoyaltyCouponRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $type = $this->input('discount_type');

        return [
            'name'                    => ['required', 'string', 'max:'.LoyaltyCoupon::MAX_NAME],
            'code'                    => ['required', 'string', 'max:'.LoyaltyCoupon::MAX_CODE, 'regex:/^\s*[A-Za-z0-9-]+\s*$/'],
            'discount_type'           => ['required', Rule::in(LoyaltyCoupon::DISCOUNT_TYPES)],
            'discount_value'          => in_array($type, [LoyaltyCoupon::FREE_SHIPPING, LoyaltyCoupon::FREE_ITEM], true)
                ? ['nullable']
                : ['required', 'numeric', 'decimal:0,2', 'gt:0', $type === LoyaltyCoupon::PERCENTAGE ? 'max:100' : 'max:'.LoyaltyCoupon::MAX_AMOUNT],
            'max_discount'            => ['exclude_unless:discount_type,'.LoyaltyCoupon::PERCENTAGE, 'nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.LoyaltyCoupon::MAX_AMOUNT],
            'starts_on'               => ['nullable', 'date_format:Y-m-d'],
            'ends_on'                 => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'channels'                => ['required', 'array', 'min:1'],
            'channels.*'              => ['string', Rule::in(array_keys(LoyaltyCoupon::CHANNELS))],
            'all_customers'           => ['required', 'boolean'],
            'group_ids'               => ['exclude_if:all_customers,true', 'array', 'max:100'],
            'group_ids.*'             => ['integer'],
            'all_items'               => ['required', 'boolean'],
            'items'                   => ['exclude_if:all_items,true', 'array', 'max:'.LoyaltyCoupon::MAX_ITEMS],
            'items.*'                 => ['array'],
            'items.*.item_id'          => ['nullable', 'integer'],
            'items.*.item_category_id' => ['nullable', 'integer'],
            'items.*.item_brand_id'    => ['nullable', 'integer'],
            'minimum'                 => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.LoyaltyCoupon::MAX_AMOUNT],
            'usage_limit'             => ['nullable', 'integer', 'min:1', 'max:'.LoyaltyCoupon::MAX_USES],
            'per_customer_limit'      => ['nullable', 'integer', 'min:1', 'max:'.LoyaltyCoupon::MAX_USES],
            'combines'                => ['sometimes', 'boolean'],
            'status'                  => ['required', Rule::in(LoyaltyCoupon::STATUSES)],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required'           => 'Give its code: what customers type, or the cashier enters.',
            'code.regex'              => 'Use letters, digits and dashes.',
            'discount_value.required' => 'Say what it takes off.',
            'discount_value.gt'       => 'Take off more than nothing.',
            'discount_value.max'      => $this->input('discount_type') === LoyaltyCoupon::PERCENTAGE ? 'Take off 100% at most.' : 'Take off less.',
            'max_discount.gt'         => 'Give a most above nothing, or none.',
            'channels.required'       => 'Choose where it is taken.',
            'channels.min'            => 'Choose where it is taken.',
            'ends_on.after_or_equal'  => 'End it on its first day or after.',
        ];
    }

    public function attributes(): array
    {
        return ['per_customer_limit' => 'uses by one customer', 'usage_limit' => 'uses in all', 'starts_on' => 'first day', 'ends_on' => 'last day', 'max_discount' => 'most off'];
    }
}
