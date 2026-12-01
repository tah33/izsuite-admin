<?php

namespace App\Http\Requests\Api\Ecommerce;

use Illuminate\Foundation\Http\FormRequest;

/** A product review rejected (Doc 19 Phase I4a), with the reason kept with it and shown to its writer. */
class RejectEcommerceReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Say why: it is kept with the review, and its writer is shown it.',
            'reason.max'      => 'Keep the reason to 500 characters.',
        ];
    }
}
