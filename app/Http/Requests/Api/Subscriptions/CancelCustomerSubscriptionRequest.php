<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerSubscription;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An active subscription cancelled (Doc 20 Phase E1), or what that would do:
 * when - at once, as its billing period ends, or on a day chosen - why, at
 * whose request, and whether its unused days are credited where its plan
 * prorates (none sent: they are).
 */
class CancelCustomerSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'when'         => ['required', Rule::in(CustomerSubscription::CANCEL_WHENS)],
            'date'         => ['exclude_unless:when,'.CustomerSubscription::CANCEL_DATE, 'required', 'date_format:Y-m-d'],
            'reason'       => ['required', 'string', 'max:500'],
            'requested_by' => ['required', Rule::in(CustomerSubscription::REQUESTED_BY)],
            'credit'       => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required'       => 'Say why it is cancelled.',
            'requested_by.required' => 'Say who asked for it.',
            'date.required'         => 'Choose the day it is cancelled.',
        ];
    }

    public function attributes(): array
    {
        return ['requested_by' => 'requested by'];
    }
}
