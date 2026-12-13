<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerSubscriptionChange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A plan's new prices applied to its subscriptions on an earlier version
 * (Doc 20 Phase E4a - 20.19), or what that would come to: the subscriptions
 * chosen; when - at their next renewal, or from a day chosen; whether each
 * customer is asked to accept it first; and a note why.
 */
class CustomerPlanPriceChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'subscription_ids'   => ['required', 'array', 'min:1', 'max:500'],
            'subscription_ids.*' => ['integer', 'distinct'],
            'effective'          => ['required', Rule::in([CustomerSubscriptionChange::RENEWAL, CustomerSubscriptionChange::DATE])],
            'effective_on'       => ['nullable', 'required_if:effective,'.CustomerSubscriptionChange::DATE, 'date_format:Y-m-d'],
            'needs_answer'       => ['sometimes', 'boolean'],
            'note'               => ['nullable', 'string', 'max:500'],
        ];
    }

    public function attributes(): array
    {
        return [
            'subscription_ids' => 'subscriptions',
            'effective'        => 'when',
            'effective_on'     => 'day',
        ];
    }

    public function messages(): array
    {
        return [
            'subscription_ids.required' => 'Choose the subscriptions that take the new price.',
            'effective_on.required_if'  => 'Choose the day the new price applies from.',
        ];
    }
}
