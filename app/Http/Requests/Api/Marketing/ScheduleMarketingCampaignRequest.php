<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\MarketingCampaign;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * When a campaign goes out (Doc 21 Phase C2a): a day and a time in the
 * business's time zone - how far ahead is MarketingCampaignService's to say.
 * Since Phase E3c, a repeat makes it recurring: every 1 to 12 days, weeks or
 * months from that first time, until a day or for a number of times - or
 * neither, until it is stopped.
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
            'send_on'      => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'send_time'    => ['required', 'date_format:H:i'],
            'repeat_unit'  => ['nullable', Rule::in(MarketingCampaign::REPEAT_UNITS)],
            'repeat_every' => ['nullable', 'required_with:repeat_unit', 'integer', 'min:1', 'max:'.MarketingCampaign::MAX_EVERY],
            'repeat_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:send_on', 'before:2100-01-01', 'prohibits:repeat_times'],
            'repeat_times' => ['nullable', 'integer', 'min:'.MarketingCampaign::MIN_TIMES, 'max:'.MarketingCampaign::MAX_TIMES],
        ];
    }

    public function messages(): array
    {
        return [
            'send_on.required'            => 'Choose the day it goes out.',
            'send_on.*'                   => 'Choose a day it goes out.',
            'send_time.required'          => 'Choose the time it goes out.',
            'send_time.*'                 => 'Choose a time it goes out, as hours and minutes.',
            'repeat_unit.*'               => 'Choose days, weeks or months.',
            'repeat_every.required_with'  => 'Say how often it goes out.',
            'repeat_every.*'              => 'Choose every 1 to '.MarketingCampaign::MAX_EVERY.'.',
            'repeat_until.after_or_equal' => 'Choose a day on or after its first.',
            'repeat_until.prohibits'      => 'Choose the day it ends or how many times it goes out, not both.',
            'repeat_until.*'              => 'Choose the day it ends.',
            'repeat_times.*'              => 'Choose '.MarketingCampaign::MIN_TIMES.' to '.MarketingCampaign::MAX_TIMES.' times.',
        ];
    }
}
