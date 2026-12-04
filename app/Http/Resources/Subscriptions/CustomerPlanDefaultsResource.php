<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** What a new plan's form starts with (Doc 20 Phase A1): the base currency, and the settings' interval and timing - and (Phase D2a) proration. */
class CustomerPlanDefaultsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'currency'       => $this->resource['currency'],
            'interval_count' => $this->resource['interval_count'],
            'interval_unit'  => $this->resource['interval_unit'],
            'timing'         => $this->resource['timing'],
            'trial_days'     => $this->resource['trial_days'],
            'trial_auto_convert' => $this->resource['trial_auto_convert'],
            'trial_charges'  => $this->resource['trial_charges'],
            'proration'      => $this->resource['proration'],
        ];
    }
}
