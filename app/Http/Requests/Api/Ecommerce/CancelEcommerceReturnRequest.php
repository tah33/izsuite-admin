<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Models\User\EcommerceReturn;
use Illuminate\Foundation\Http\FormRequest;

/** A return not yet received cancelled by the business (Doc 19 Phase I1b), with why - its customer is shown it. */
class CancelEcommerceReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:'.EcommerceReturn::MAX_TEXT],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Say why: the customer is shown it.',
            'reason.max'      => 'Keep the reason to 2000 characters.',
        ];
    }
}
