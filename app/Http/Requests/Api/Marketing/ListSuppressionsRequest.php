<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\MarketingConsent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The suppression list's filters (Doc 21 Phase A2a): standing or removed, a channel, and a search. */
class ListSuppressionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'state'   => ['nullable', 'string', Rule::in(['active', 'removed'])],
            'channel' => ['nullable', 'string', Rule::in(MarketingConsent::CHANNELS)],
            'search'  => ['nullable', 'string', 'max:100'],
            'page'    => ['nullable', 'integer', 'min:1'],
        ];
    }
}
