<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\MarketingCampaign;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase C2a: a page of the business's campaigns - by name, or with a status. */
class ListMarketingCampaignsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(MarketingCampaign::STATUSES)],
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
