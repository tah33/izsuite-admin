<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\MarketingTemplate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase C1a: a page of the business's e-mail templates - by name, or with a status. */
class ListMarketingTemplatesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(MarketingTemplate::STATUSES)],
            'page'   => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'status.in' => 'Choose Draft, Active or Inactive.',
        ];
    }
}
