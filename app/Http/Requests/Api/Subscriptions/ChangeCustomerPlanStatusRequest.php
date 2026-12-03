<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A plan made active, inactive or archived - or restored, as inactive (Doc 20 Phase A1). */
class ChangeCustomerPlanStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in([CustomerPlan::ACTIVE, CustomerPlan::INACTIVE, CustomerPlan::ARCHIVED])],
        ];
    }
}
