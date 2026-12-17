<?php

namespace App\Http\Requests\Api\Marketing;

use App\Services\Api\Marketing\MarketingSendingControls;
use App\Support\Countries;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Settings → Marketing's Sending Controls (Doc 21 section 21.18, Phase
 * C4a): each limit empty for none; the frequency cap with its days, the
 * quiet hours with both ends, or neither.
 */
class SaveMarketingSendingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'daily_limit'    => ['present', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'campaign_limit' => ['present', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'frequency_cap'  => ['present', 'nullable', 'integer', 'min:1', 'max:50'],
            'frequency_days' => ['nullable', 'required_with:frequency_cap', 'integer', 'min:1', 'max:90'],
            'quiet_from'     => ['present', 'nullable', 'date_format:H:i', 'required_with:quiet_until'],
            'quiet_until'    => ['present', 'nullable', 'date_format:H:i', 'required_with:quiet_from', 'different:quiet_from'],
            'countries'      => ['present', 'array', 'max:250'],
            'countries.*'    => ['string', 'distinct', Rule::in(Countries::codes())],
            'retries'        => ['required', 'integer', 'min:0', 'max:'.MarketingSendingControls::MAX_RETRIES],
        ];
    }

    public function messages(): array
    {
        $daily    = 'Enter a whole number of e-mails a day, or leave it empty for no limit.';
        $campaign = 'Enter a whole number of recipients, or leave it empty for no limit.';
        $cap      = 'Enter from 1 to 50 campaign e-mails, or leave it empty for no cap.';
        $days     = 'Enter from 1 to 90 days.';
        $time     = 'Enter a time as hours and minutes, such as 21:00.';
        $tries    = 'Choose from 0 to 3 more tries.';

        return [
            'daily_limit.integer'        => $daily,
            'daily_limit.min'            => $daily,
            'daily_limit.max'            => $daily,
            'campaign_limit.integer'     => $campaign,
            'campaign_limit.min'         => $campaign,
            'campaign_limit.max'         => $campaign,
            'frequency_cap.integer'      => $cap,
            'frequency_cap.min'          => $cap,
            'frequency_cap.max'          => $cap,
            'frequency_days.required_with' => 'Say over how many days, from 1 to 90.',
            'frequency_days.integer'     => $days,
            'frequency_days.min'         => $days,
            'frequency_days.max'         => $days,
            'quiet_from.date_format'     => $time,
            'quiet_from.required_with'   => 'Give the quiet hours\' start too, or neither.',
            'quiet_until.date_format'    => $time,
            'quiet_until.required_with'  => 'Give the quiet hours\' end too, or neither.',
            'quiet_until.different'      => 'Choose an end other than the start.',
            'countries.array'            => 'Choose countries from the list.',
            'countries.max'              => 'Choose up to :max countries.',
            'countries.*.in'             => 'Choose countries from the list.',
            'countries.*.distinct'       => 'Choose each country once.',
            'retries.required'           => $tries,
            'retries.integer'            => $tries,
            'retries.min'                => $tries,
            'retries.max'                => $tries,
        ];
    }
}
