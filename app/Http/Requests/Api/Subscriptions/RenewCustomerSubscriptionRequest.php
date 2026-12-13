<?php

namespace App\Http\Requests\Api\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A subscription's next term confirmed by hand (Doc 20 Phase E4b): whether
 * the customer confirmed it - required where the settings ask for it - and
 * then how.
 */
class RenewCustomerSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'confirmed'    => ['sometimes', 'boolean'],
            'confirmation' => ['exclude_unless:confirmed,true', 'required', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return ['confirmation.required' => 'Say how the customer confirmed it.'];
    }

    public function attributes(): array
    {
        return ['confirmation' => 'how it was confirmed'];
    }
}
