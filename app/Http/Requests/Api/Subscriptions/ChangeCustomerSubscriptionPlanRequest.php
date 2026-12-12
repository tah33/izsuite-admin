<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerSubscriptionChange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A subscription moved to another plan (Doc 20 Phase E3a - 20.18), or what
 * that would come to: the plan and the version the form showed; each of that
 * version's lines with its quantity where it is priced by quantity, and the
 * add-ons taken, by their place in it - as a new subscription's are; when -
 * today, on a day chosen, or at its next renewal; why; and the customer's
 * confirmation and how it was given.
 */
class ChangeCustomerSubscriptionPlanRequest extends FormRequest
{
    private const QUANTITY = ['numeric', 'decimal:0,3', 'gt:0', 'max:999999999.999'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'customer_plan_id'  => ['required', 'integer'],
            'plan_version'      => ['required', 'integer', 'min:1'],
            'lines'             => ['present', 'array', 'max:50'],
            'lines.*.quantity'  => ['nullable', ...self::QUANTITY],
            'addons'            => ['sometimes', 'array', 'max:20'],
            'addons.*.index'    => ['required', 'integer', 'min:0'],
            'addons.*.quantity' => ['nullable', ...self::QUANTITY],
            'effective'         => ['required', Rule::in([CustomerSubscriptionChange::NOW, CustomerSubscriptionChange::DATE, CustomerSubscriptionChange::RENEWAL])],
            'effective_on'      => ['nullable', 'required_if:effective,'.CustomerSubscriptionChange::DATE, 'date_format:Y-m-d'],
            'reason'            => ['required', 'string', 'max:500'],
            'confirmed'         => ['sometimes', 'boolean'],
            'confirmation'      => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return [
            'customer_plan_id'  => 'plan',
            'lines.*.quantity'  => 'quantity',
            'addons.*.quantity' => 'quantity',
            'effective'         => 'when',
            'effective_on'      => 'day',
            'confirmation'      => 'how it was confirmed',
        ];
    }

    public function messages(): array
    {
        return [
            'customer_plan_id.required' => 'Choose the plan it moves to.',
            'effective_on.required_if'  => 'Choose the day it changes plan.',
            'reason.required'           => 'Say why it changes plan.',
        ];
    }
}
