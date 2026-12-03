<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A row of the Plans page (Doc 20 Phase A1). */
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
            'version'        => $this->version,
        ];
    }
}
