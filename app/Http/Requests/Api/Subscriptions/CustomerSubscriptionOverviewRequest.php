<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Services\Reports\ReportPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The Subscriptions Overview's period (Doc 20 Phase I1): one of the Dashboard's ranges - This Month unless told - or a custom one's days. */
class CustomerSubscriptionOverviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'range'     => ['nullable', Rule::in(ReportPeriod::RANGES)],
            'date_from' => ['required_if:range,custom', 'nullable', 'date'],
            'date_to'   => ['required_if:range,custom', 'nullable', 'date', 'after_or_equal:date_from'],
        ];
    }
}
