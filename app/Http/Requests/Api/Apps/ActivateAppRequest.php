<?php

namespace App\Http\Requests\Api\Apps;

use App\Models\User\CustomerSubscriptionSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Turning an app on - Subscriptions, on again, with how the billing periods
 * missed while it was off are invoiced, when its dialog asks (Doc 20 section
 * 20.38 - Phase J5b).
 */
class ActivateAppRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'missed_invoices' => ['sometimes', 'nullable', Rule::in(CustomerSubscriptionSetting::MISSED_RULES)],
        ];
    }

    public function messages(): array
    {
        return [
            'missed_invoices.in' => 'Choose how the missed billing periods are invoiced.',
        ];
    }
}
