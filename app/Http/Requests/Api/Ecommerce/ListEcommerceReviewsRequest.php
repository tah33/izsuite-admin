<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Models\User\EcommerceReview;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The Reviews page's filters (Doc 19 Phase I4a): a status, a rating, the storefront, and a product, name, e-mail or words searched for. */
class ListEcommerceReviewsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status'        => ['nullable', Rule::in(EcommerceReview::STATUSES)],
            'rating'        => ['nullable', 'integer', 'min:1', 'max:5'],
            'storefront_id' => ['nullable', 'integer'],
            'search'        => ['nullable', 'string', 'max:100'],
        ];
    }
}
