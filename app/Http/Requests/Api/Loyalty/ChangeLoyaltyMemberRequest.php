<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyMembership;
use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase F2a: why a loyalty membership is suspended or closed - if a reason is given. */
class ChangeLoyaltyMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:'.LoyaltyMembership::MAX_REASON],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.max' => 'Keep the reason to '.LoyaltyMembership::MAX_REASON.' characters.',
        ];
    }
}
