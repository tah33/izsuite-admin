<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyMembership;
use App\Repositories\User\LoyaltyMembershipRepository;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase F2a: the loyalty members list's search and filters - "any" status for the closed too. */
class ListLoyaltyMembersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search'       => ['nullable', 'string', 'max:100'],
            'programme_id' => ['nullable', 'integer', 'min:1'],
            'contact_id'   => ['nullable', 'integer', 'min:1'],
            'tier_id'      => ['nullable', 'integer', 'min:1'],
            'status'       => ['nullable', Rule::in([...LoyaltyMembership::STATUSES, LoyaltyMembershipRepository::ANY_STATUS])],
            'page'         => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'status.in' => 'Choose one of the statuses listed.',
        ];
    }
}
