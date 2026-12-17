<?php

namespace App\Http\Requests\Api\Marketing;

use Illuminate\Foundation\Http\FormRequest;

/**
 * When a campaign goes out (Doc 21 Phase C2a): a day and a time in the
 * business's time zone - how far ahead is MarketingCampaignService's to say.
 */
class ScheduleMarketingCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'send_on'   => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'send_time' => ['required', 'date_format:H:i'],
        ];
    }

    public function messages(): array
    {
        return [
            'send_on.required'    => 'Choose the day it goes out.',
            'send_on.*'           => 'Choose a day it goes out.',
            'send_time.required'  => 'Choose the time it goes out.',
            'send_time.*'         => 'Choose a time it goes out, as hours and minutes.',
        ];
    }
}
