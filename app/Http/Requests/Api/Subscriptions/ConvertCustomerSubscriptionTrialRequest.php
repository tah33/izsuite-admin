<?php

namespace App\Http\Requests\Api\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;

/** A subscription in its trial made active now (Doc 20 section 20.15 - Phase D1): the customer's agreement to be billed confirmed, with how they agreed. */
class ConvertCustomerSubscriptionTrialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'agreed'    => ['accepted'],
            'agreement' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'agreed.accepted' => 'Confirm the customer has agreed to be billed.',
        ];
    }
}
