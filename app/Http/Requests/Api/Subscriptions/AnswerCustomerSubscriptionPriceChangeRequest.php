<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerSubscriptionChange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A customer's answer to a price change that asked them to accept it (Doc 20
 * Phase E4a - 20.19), recorded by a member: accepted or declined, and how
 * they gave it.
 */
class AnswerCustomerSubscriptionPriceChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'answer' => ['required', Rule::in(CustomerSubscriptionChange::ANSWERS)],
            'how'    => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return ['how' => 'how they answered'];
    }

    public function messages(): array
    {
        return ['answer.required' => 'Choose whether they accepted it or declined it.'];
    }
}
