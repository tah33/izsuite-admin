<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerUsageRecord;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The Usage page's filters (Doc 20 Phase F1): its search by subscription
 * number, customer, metric or reference; its status; its metric; and one
 * subscription's - a subscription's Usage card opens it so.
 */
class ListCustomerUsageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search'          => ['nullable', 'string', 'max:100'],
            // Phase F2: invoiced too - approved usage billed on an invoice that stands.
            'status'          => ['nullable', Rule::in([...CustomerUsageRecord::STATUSES, CustomerUsageRecord::INVOICED])],
            'usage_metric_id' => ['nullable', 'integer'],
            'subscription_id' => ['nullable', 'integer'],
        ];
    }
}
