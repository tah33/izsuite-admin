<?php

namespace App\Http\Requests\Api\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A usage metric added or changed in Settings → Customer Subscriptions (Doc
 * 20 Phase A2): its code, unique in the business, its name, its unit - what
 * one of it is called - and whether it is active.
 */
class SaveCustomerUsageMetricRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code'      => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'name'      => ['required', 'string', 'max:100'],
            'unit'      => ['required', 'string', 'max:30'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.regex' => 'Use letters, digits, dashes, dots and underscores.',
        ];
    }
}
