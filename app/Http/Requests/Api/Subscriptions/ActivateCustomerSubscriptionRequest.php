<?php

namespace App\Http\Requests\Api\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A draft subscription activated (Doc 20 section 20.11 - Phase B1): the
 * customer's agreement confirmed, with how they agreed - or (Phase D1) its
 * trial started, their agreement to be billed after it optional.
 * CustomerSubscriptionService asks for it where it is needed.
 */
class ActivateCustomerSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'agreed'    => ['sometimes', 'boolean'],
            'agreement' => ['nullable', 'string', 'max:255'],
        ];
    }

}
