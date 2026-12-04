<?php

namespace App\Http\Requests\Api\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;

/** A draft subscription activated (Doc 20 section 20.11 - Phase B1): the customer's agreement confirmed, with how they agreed. */
class ActivateCustomerSubscriptionRequest extends FormRequest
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
            'agreed.accepted' => 'Confirm the customer has agreed to it.',
        ];
    }
}
