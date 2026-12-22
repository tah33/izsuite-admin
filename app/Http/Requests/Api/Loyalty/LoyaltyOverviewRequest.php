<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Services\Reports\ReportPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LoyaltyOverviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Loyalty's Overview (Doc 21 section 21.4 - Phase I3a): its period - one
     * of the Dashboard's ranges, This Month unless told, or two days - and a
     * location, customer group and programme, each left out for all. The ids
     * narrow what the user sees; one of another business finds nothing.
     */
    public function rules(): array
    {
        return [
            'range'        => ['nullable', Rule::in(ReportPeriod::RANGES)],
            'date_from'    => ['nullable', 'required_with:date_to', 'date_format:Y-m-d'],
            'date_to'      => ['nullable', 'required_with:date_from', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'location_id'  => ['nullable', 'integer'],
            'group_id'     => ['nullable', 'integer'],
            'programme_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'date_from.required_with' => 'Choose both dates of the range.',
            'date_to.required_with'   => 'Choose both dates of the range.',
            'date_to.after_or_equal'  => 'The range ends before it starts.',
        ];
    }
}
