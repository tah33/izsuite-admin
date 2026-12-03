<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The Plans page's filters (Doc 20 Phase A1): its search by name or code, its status and billing model. */
class ListCustomerPlansRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search'        => ['nullable', 'string', 'max:100'],
            'status'        => ['nullable', Rule::in(CustomerPlan::STATUSES)],
            'billing_model' => ['nullable', Rule::in(CustomerPlan::MODELS)],
        ];
    }
}
