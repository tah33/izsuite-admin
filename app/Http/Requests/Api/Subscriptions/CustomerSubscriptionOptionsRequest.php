<?php

namespace App\Http\Requests\Api\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;

/**
 * What a subscription's form asks its options with (Doc 20 Phases B1, I2a,
 * I2b and I3): a draft's own plan, kept among them whatever its status; from
 * a customer's page, the customer a new one is for; from a quotation's or
 * sales order's, the document it is made from; from a won opportunity's, the
 * opportunity.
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
            'plan_id'        => ['nullable', 'integer'],
            'contact_id'     => ['nullable', 'integer'],
            'document_id'    => ['nullable', 'integer'],
            'opportunity_id' => ['nullable', 'integer'],
        ];
    }
}
