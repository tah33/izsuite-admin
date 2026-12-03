<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Settings → Customer Subscriptions (Doc 20 Phase A1): the prefix of the
 * subscriptions' numbers, and what a new plan starts with - its billing
 * interval (so many days, weeks, months or years) and timing.
 */
class SaveCustomerSubscriptionSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'subscription_prefix'    => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9\/-]+$/'],
            'default_interval_unit'  => ['required', Rule::in(array_keys(CustomerPlan::UNITS))],
            'default_interval_count' => ['required', 'integer', 'min:1', 'max:'.(CustomerPlan::UNITS[$this->input('default_interval_unit')] ?? 366)],
            'default_timing'         => ['required', Rule::in(CustomerPlan::TIMINGS)],
        ];
    }

    public function attributes(): array
    {
        return [
            'subscription_prefix'    => 'prefix',
            'default_interval_unit'  => 'interval',
            'default_interval_count' => 'interval',
            'default_timing'         => 'timing',
        ];
    }

    public function messages(): array
    {
        return [
            'subscription_prefix.regex' => 'Use letters, digits, dashes and slashes.',
        ];
    }
}
