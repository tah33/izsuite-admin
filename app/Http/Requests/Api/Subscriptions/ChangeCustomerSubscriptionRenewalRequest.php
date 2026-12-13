<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** How a subscription with a term is renewed from now on (Doc 20 Phase E4b) - and (E4c) its price at renewal. */
class ChangeCustomerSubscriptionRenewalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'renewal'       => ['required', Rule::in(CustomerPlan::RENEWALS)],
            'renewal_price' => ['sometimes', Rule::in(CustomerPlan::RENEWAL_PRICES)],
        ];
    }

    public function messages(): array
    {
        return ['renewal.required' => 'Choose how it is renewed.', 'renewal.in' => 'Choose how it is renewed.', 'renewal_price.in' => 'Choose what it is billed at renewal.'];
    }
}
