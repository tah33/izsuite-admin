<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Settings → Marketing's Sending Controls (Doc 21 Phase C4a): the
 * business's own - null where it sets no limit - its time zone, which the
 * quiet hours are in, and its plan's campaign e-mails a month, with those
 * sent this month.
 */
class MarketingSendingControlsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $controls = $this->resource;

        return [
            'daily_limit'    => $controls['daily_limit'],
            'campaign_limit' => $controls['campaign_limit'],
            'frequency_cap'  => $controls['frequency_cap'],
            'frequency_days' => $controls['frequency_days'],
            'quiet_from'     => $controls['quiet_from'],
            'quiet_until'    => $controls['quiet_until'],
            'countries'      => $controls['countries'],
            'retries'        => $controls['retries'],
            'timezone'       => $controls['zone'],
            'allowance'      => $controls['allowance'],
        ];
    }
}
