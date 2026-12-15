<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Http\Requests\Api\Subscriptions\Concerns\ChecksSubscriptionDetails;
use App\Models\User\Contact;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\Location;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A customer subscription made, or a draft changed (Doc 20 sections 20.9 and
 * 20.11 - Phases B1 and B2): its customer, plan - with the version the form
 * showed - and location; its start and billing anchor (none: its start); a
 * quantity for each of the plan's lines, used where the line is priced by
 * quantity, and the plan's add-ons taken, by their place among them, each
 * with its quantity where it needs one; its details (ChecksSubscriptionDetails);
 * and its discount - a percentage (to 100) or an amount each period.
 *
 * Made active at once, the customer's agreement is confirmed, with how they
 * agreed - or, with a trial (Phase D1: to the day it ends, none for none), its
 * trial started, that agreement optional. CustomerSubscriptionService checks
 * the rest.
 */
class SaveCustomerSubscriptionRequest extends FormRequest
{
    use ChecksSubscriptionDetails;

    private const QUANTITY = ['nullable', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999.999'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $workspace = $this->attributes->get('workspace');

        return [
            'contact_id'         => ['required', 'integer', Rule::exists(Contact::class, 'id')->where('workspace_id', $workspace?->id)],
            'customer_plan_id'   => ['required', 'integer', Rule::exists(CustomerPlan::class, 'id')->where('workspace_id', $workspace?->id)],
            'plan_version'       => ['required', 'integer', 'min:1'],
            'location_id'        => ['required', 'integer', Rule::exists(Location::class, 'id')->where('workspace_id', $workspace?->id)],
            'start_date'         => ['required', 'date_format:Y-m-d'],
            'anchor_date'        => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'trial_end_date'     => ['nullable', 'date_format:Y-m-d', 'after:start_date'],
            // Phase E4b: its renewal, where its plan version has a term - none sent: the version's.
            'renewal'            => ['sometimes', Rule::in(CustomerPlan::RENEWALS)],
            'renewal_price'      => ['sometimes', Rule::in(CustomerPlan::RENEWAL_PRICES)],
            'lines'              => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.quantity'   => self::QUANTITY,
            'addons'             => ['nullable', 'array', 'max:20'],
            'addons.*.index'     => ['required', 'integer', 'min:0', 'distinct'],
            'addons.*.quantity'  => self::QUANTITY,
            ...$this->detailRules(),
            'discount_type'      => ['nullable', Rule::in(CustomerSubscription::DISCOUNTS)],
            'discount_value'     => ['exclude_without:discount_type', 'required', 'numeric', 'decimal:0,2', 'gt:0', $this->input('discount_type') === CustomerSubscription::PERCENT ? 'max:100' : 'max:9999999999999.99'],
            'status'             => ['sometimes', Rule::in([CustomerSubscription::DRAFT, CustomerSubscription::ACTIVE])],
            // Activated at once: the customer's agreement confirmed (20.11) - for a trial, to be billed after it, optional.
            'agreed'             => ['exclude_unless:status,'.CustomerSubscription::ACTIVE, 'boolean'],
            'agreement'          => ['nullable', 'string', 'max:255'],
            // Phase I2b: a new one made from a quotation or sales order - checked by CustomerSubscriptionSources.
            'source_document_id' => ['nullable', 'integer'],
            // Phase I3: or from a won opportunity - checked by CustomerSubscriptionOpportunities; not both.
            'opportunity_id'     => ['nullable', 'integer', 'prohibits:source_document_id'],
        ];
    }

    public function attributes(): array
    {
        return [
            'contact_id'         => 'customer',
            'customer_plan_id'   => 'plan',
            'location_id'        => 'location',
            'anchor_date'        => 'billing anchor',
            'trial_end_date'     => 'trial\'s end',
            'lines.*.quantity'   => 'quantity',
            'addons.*.quantity'  => 'quantity',
            'invoice_method'     => 'invoices',
            'discount_value'     => 'discount',
            'source_document_id' => 'quotation or sales order',
            'opportunity_id'     => 'opportunity',
        ];
    }

    public function messages(): array
    {
        return [
            'contact_id.exists'          => 'Choose one of your customers.',
            'customer_plan_id.exists'    => 'Choose one of your plans.',
            'location_id.exists'         => 'Choose one of your locations.',
            'anchor_date.after_or_equal' => 'Anchor it on its start or after it.',
            'trial_end_date.after'       => 'End its trial after its start.',
            'addons.*.index.distinct'    => 'An add-on is taken once.',
            'discount_value.max'         => $this->input('discount_type') === CustomerSubscription::PERCENT ? 'A percentage is 100 at most.' : 'The discount must not be greater than 9999999999999.99.',
        ];
    }
}
