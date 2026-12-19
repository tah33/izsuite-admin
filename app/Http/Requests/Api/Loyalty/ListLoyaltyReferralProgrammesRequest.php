<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyReferralProgramme;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase H3a: a page of referral programmes, by name and by where they stand today. */
class ListLoyaltyReferralProgrammesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in([...LoyaltyReferralProgramme::STATUSES, LoyaltyReferralProgramme::SCHEDULED, LoyaltyReferralProgramme::OVER])],
            'page'   => ['nullable', 'integer', 'min:1'],
        ];
    }
}
