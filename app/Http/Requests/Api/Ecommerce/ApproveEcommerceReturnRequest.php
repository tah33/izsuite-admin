<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Models\User\EcommerceReturn;
use Illuminate\Foundation\Http\FormRequest;

/** A return request approved (Doc 19 Phase I1a), with instructions for sending its products back - none to keep them to the e-mail's words. */
class ApproveEcommerceReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'instructions' => ['nullable', 'string', 'max:'.EcommerceReturn::MAX_TEXT],
        ];
    }

    public function messages(): array
    {
        return [
            'instructions.max' => 'Keep the instructions to 2000 characters.',
        ];
    }
}
