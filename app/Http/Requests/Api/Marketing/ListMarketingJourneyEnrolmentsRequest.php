<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\MarketingJourneyEnrolment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase E1: a page of who went into a journey - by status, and contacts' names or e-mail addresses. */
class ListMarketingJourneyEnrolmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(MarketingJourneyEnrolment::STATUSES)],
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
