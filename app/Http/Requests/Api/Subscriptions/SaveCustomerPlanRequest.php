<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\Contact;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanLine;
use App\Models\User\Item;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A subscription plan made or changed (Doc 20 sections 20.5 to 20.8 - Phase
 * A1): its code and name, public description, currency, billing interval -
 * so many days, weeks, months or years - and timing, payment terms in days
 * (none: the customer's or the business's), notes and terms, and its lines:
 * at least one item the business sells, each at a fixed price for its
 * quantity or at a price per unit of the subscription's quantity. A new
 * plan is a draft, or active at once; a plan's status is changed apart.
 */
class SaveCustomerPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $workspace = $this->attributes->get('workspace');

        return [
            'code'                  => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'name'                  => ['required', 'string', 'max:100'],
            'description'           => ['nullable', 'string', 'max:2000'],
            'status'                => ['sometimes', Rule::in([CustomerPlan::DRAFT, CustomerPlan::ACTIVE])],
            'currency'              => ['required', 'string', Rule::in($workspace?->currencyCodes() ?? [])],
            'interval_unit'         => ['required', Rule::in(array_keys(CustomerPlan::UNITS))],
            'interval_count'        => ['required', 'integer', 'min:1', 'max:'.(CustomerPlan::UNITS[$this->input('interval_unit')] ?? 366)],
            'timing'                => ['required', Rule::in(CustomerPlan::TIMINGS)],
            'payment_terms'         => ['nullable', 'integer', 'min:0', 'max:'.Contact::MAX_PAYMENT_TERMS],
            'notes'                 => ['nullable', 'string', 'max:5000'],
            'lines'                 => ['required', 'array', 'min:1', 'max:50'],
            // A line it has, kept where it is.
            'lines.*.id'            => ['nullable', 'integer'],
            'lines.*.item_id'       => ['required', 'integer', Rule::exists(Item::class, 'id')->where('workspace_id', $workspace?->id)->whereIn('usage', [Item::USAGE_SALES, Item::USAGE_BOTH])],
            'lines.*.description'   => ['nullable', 'string', 'max:500'],
            'lines.*.billing_model' => ['required', Rule::in(CustomerPlanLine::MODELS)],
            'lines.*.quantity'      => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999.999'],
            // Kept as it is, or the item's, without Manage Pricing (CustomerPlanService).
            'lines.*.unit_price'    => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
        ];
    }

    public function attributes(): array
    {
        return [
            'interval_count'        => 'interval',
            'interval_unit'         => 'interval',
            'lines.*.item_id'       => 'item',
            'lines.*.description'   => 'description',
            'lines.*.billing_model' => 'billing model',
            'lines.*.quantity'      => 'quantity',
            'lines.*.unit_price'    => 'price',
        ];
    }

    public function messages(): array
    {
        return [
            'code.regex'             => 'Use letters, digits, dashes, dots and underscores.',
            'lines.required'         => 'Add at least one product or service.',
            'lines.min'              => 'Add at least one product or service.',
            'lines.*.item_id.exists' => 'Choose an item the business sells.',
        ];
    }
}
