<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A row of the Plans page (Doc 20 Phases A1 and A2): its price each period, and whether usage comes on top. */
class CustomerPlanListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'code'           => $this->code,
            'name'           => $this->name,
            'status'         => $this->status,
            'billing_model'  => $this->billing_model,
            'currency'       => $this->currency,
            'interval_count' => $this->interval_count,
            'interval_unit'  => $this->interval_unit,
            'timing'         => $this->timing,
            'amount'         => $this->amount,
            'one_time_amount' => $this->one_time_amount,
            'trial_days'     => $this->trial_days,
            'has_usage'      => (bool) $this->has_usage,
            'version'        => $this->version,
        ];
    }
}
