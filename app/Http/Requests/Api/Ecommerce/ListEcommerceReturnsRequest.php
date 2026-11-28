<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Models\User\EcommerceReturn;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The Returns page's filters (Doc 19 Phase I1a): a status, the storefront, and a number, order number, name or e-mail searched for. */
class ListEcommerceReturnsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status'        => ['nullable', Rule::in(EcommerceReturn::STATUSES)],
            'storefront_id' => ['nullable', 'integer'],
            'search'        => ['nullable', 'string', 'max:100'],
        ];
    }
}
