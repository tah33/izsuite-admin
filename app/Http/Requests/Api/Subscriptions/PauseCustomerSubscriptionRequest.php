<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerSubscriptionPause;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An active subscription paused (Doc 20 Phase E2a), or what that would do:
 * why, its billing meanwhile - stopped, continued, (Phase E2b) its term extended or (E2c) a prorated adjustment - its service access -
 * kept or suspended - and the day it is expected to resume (none: resumed
 * by hand).
 */
class PauseCustomerSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason'     => ['required', 'string', 'max:255'],
            'billing'    => ['required', Rule::in(CustomerSubscriptionPause::BILLINGS)],
            'access'     => ['required', Rule::in(CustomerSubscriptionPause::ACCESS)],
            'resumes_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required'  => 'Say why it is paused.',
            'billing.required' => 'Choose its billing while it is paused.',
            'access.required'  => 'Choose its service access while it is paused.',
        ];
    }

    public function attributes(): array
    {
        return ['resumes_on' => 'day it resumes'];
    }
}
