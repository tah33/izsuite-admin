<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerSubscription;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The Subscriptions page's filters (Doc 20 Phase B1): its search by number, customer or plan, its status and plan - and (Phase I2a) a customer's, on their contact page. */
class ListCustomerSubscriptionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search'     => ['nullable', 'string', 'max:100'],
            'status'     => ['nullable', Rule::in([...CustomerSubscription::STATUSES, CustomerSubscription::PAST_DUE, CustomerSubscription::SUSPENDED])],
            'plan_id'    => ['nullable', 'integer'],
            'contact_id' => ['nullable', 'integer'],
            // Doc 20 Phase I3: those made from an opportunity, for its page.
            'opportunity_id' => ['nullable', 'integer'],
        ];
    }
}
