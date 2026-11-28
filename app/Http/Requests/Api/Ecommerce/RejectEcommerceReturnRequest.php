<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Models\User\EcommerceReturn;
use Illuminate\Foundation\Http\FormRequest;

/** A return request rejected (Doc 19 Phase I1a), with the reason its customer is shown. */
class RejectEcommerceReturnRequest extends FormRequest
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
