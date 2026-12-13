<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** How a subscription with a term is renewed from now on (Doc 20 Phase E4b). */
class ChangeCustomerSubscriptionRenewalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'renewal' => ['required', Rule::in(CustomerPlan::RENEWALS)],
        ];
    }

    public function messages(): array
    {
        return ['renewal.required' => 'Choose how it is renewed.', 'renewal.in' => 'Choose how it is renewed.'];
    }
}
