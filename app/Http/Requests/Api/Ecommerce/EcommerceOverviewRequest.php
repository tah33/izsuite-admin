<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Services\Reports\ReportPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The eCommerce Overview's period (Doc 19 Phase J1): one of the Dashboard's ranges - This Month unless told - or a custom one's days. */
class EcommerceOverviewRequest extends FormRequest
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
