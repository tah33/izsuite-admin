<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyCoupon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase G1a: a page of coupons, by name or code and by where they stand today. */
class ListLoyaltyCouponsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(LoyaltyCoupon::STATES)],
            'page'   => ['nullable', 'integer', 'min:1'],
        ];
    }
}
