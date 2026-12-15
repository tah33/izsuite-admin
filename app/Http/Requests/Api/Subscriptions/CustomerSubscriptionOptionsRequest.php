<?php

namespace App\Http\Requests\Api\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;

/**
 * What a subscription's form asks its options with (Doc 20 Phases B1 and
 * I2a): a draft's own plan, kept among them whatever its status, and - from a
 * customer's page - the customer a new one is for.
 */
class CustomerSubscriptionOptionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'plan_id'    => ['nullable', 'integer'],
            'contact_id' => ['nullable', 'integer'],
        ];
    }
}
