<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\Contact;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\Location;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A customer subscription made, or a draft changed (Doc 20 sections 20.9 and
 * 20.11 - Phase B1): its customer, plan - with the version the form showed -
 * and location; its start and billing anchor (none: its start); a quantity
 * for each of the plan's lines, used where the line is priced by quantity,
 * and the plan's add-ons taken, by their place among them, each with its
 * quantity where it needs one; how its invoices are made, payment terms
 * (none: the customer's), the customer's reference and notes.
 *
 * Made active at once, the customer's agreement is confirmed, with how they
 * agreed. CustomerSubscriptionService checks the rest.
 */
class SaveCustomerSubscriptionRequest extends FormRequest
{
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
            'lines'              => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.quantity'   => self::QUANTITY,
            'addons'             => ['nullable', 'array', 'max:20'],
            'addons.*.index'     => ['required', 'integer', 'min:0', 'distinct'],
            'addons.*.quantity'  => self::QUANTITY,
            'invoice_method'     => ['required', Rule::in(CustomerSubscription::INVOICE_METHODS)],
            'payment_terms'      => ['nullable', 'integer', 'min:0', 'max:'.Contact::MAX_PAYMENT_TERMS],
            'customer_reference' => ['nullable', 'string', 'max:100'],
            'notes'              => ['nullable', 'string', 'max:5000'],
            'status'             => ['sometimes', Rule::in(CustomerSubscription::STATUSES)],
            // Activated at once: the customer's agreement confirmed (20.11).
            'agreed'             => ['exclude_unless:status,'.CustomerSubscription::ACTIVE, 'accepted'],
            'agreement'          => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return [
            'contact_id'        => 'customer',
            'customer_plan_id'  => 'plan',
            'location_id'       => 'location',
            'anchor_date'       => 'billing anchor',
            'lines.*.quantity'  => 'quantity',
            'addons.*.quantity' => 'quantity',
            'invoice_method'    => 'invoices',
        ];
    }

    public function messages(): array
    {
        return [
            'contact_id.exists'          => 'Choose one of your customers.',
            'customer_plan_id.exists'    => 'Choose one of your plans.',
            'location_id.exists'         => 'Choose one of your locations.',
            'anchor_date.after_or_equal' => 'Anchor it on its start or after it.',
            'addons.*.index.distinct'    => 'An add-on is taken once.',
            'agreed.accepted'            => 'Confirm the customer has agreed to it.',
        ];
    }
}
