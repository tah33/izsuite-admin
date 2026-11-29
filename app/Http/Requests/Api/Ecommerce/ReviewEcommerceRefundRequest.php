<?php

namespace App\Http\Requests\Api\Ecommerce;

use Illuminate\Foundation\Http\FormRequest;

/** Where a refund of an online order starts (Doc 19 Phase I2a): from one of its received returns, when given. */
class ReviewEcommerceRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'return_id' => ['nullable', 'integer'],
        ];
    }
}
