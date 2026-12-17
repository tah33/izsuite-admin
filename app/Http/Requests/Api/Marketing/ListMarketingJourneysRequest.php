<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\MarketingJourney;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase E1: a page of the journeys - by name, and status (the archived only when asked for). */
class ListMarketingJourneysRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(MarketingJourney::STATUSES)],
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
