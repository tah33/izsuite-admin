<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyReferral;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase H3a: a page of referrals, by status, programme or referrer, and by code or name. */
class ListLoyaltyReferralsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search'       => ['nullable', 'string', 'max:100'],
            'status'       => ['nullable', Rule::in(LoyaltyReferral::STATUSES)],
            'programme_id' => ['nullable', 'integer'],
            'referrer_id'  => ['nullable', 'integer'],
            'page'         => ['nullable', 'integer', 'min:1'],
        ];
    }
}
