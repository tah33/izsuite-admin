<?php

namespace App\Http\Requests\Api\Billing;

use Illuminate\Foundation\Http\FormRequest;

/** Cancelling the business's plan - what Billing Starter turns off reviewed, where asked (Doc 20 Phase J5b). */
class CancelSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reviewed' => ['sometimes', 'boolean'],
        ];
    }
}
