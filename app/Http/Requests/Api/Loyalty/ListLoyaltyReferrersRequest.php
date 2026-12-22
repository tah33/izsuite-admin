<?php

namespace App\Http\Requests\Api\Loyalty;

use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase H3a: a page of referrers - their codes - by code or name, blocked or not; one customer's, for their page (Phase H3b). */
class ListLoyaltyReferrersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search'     => ['nullable', 'string', 'max:100'],
            'blocked'    => ['nullable', 'boolean'],
            'contact_id' => ['nullable', 'integer', 'min:1'],
            'page'       => ['nullable', 'integer', 'min:1'],
        ];
    }
}
