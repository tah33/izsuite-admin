<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyProgramme;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase F1a: a page of the loyalty programmes - by name, and status (the archived only when asked for). */
class ListLoyaltyProgrammesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(LoyaltyProgramme::STATUSES)],
            'page'   => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'status.in' => 'Choose one of the statuses listed.',
        ];
    }
}
