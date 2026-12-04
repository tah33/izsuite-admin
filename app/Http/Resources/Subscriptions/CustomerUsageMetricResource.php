<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A usage metric (Doc 20 Phase A2), as Settings → Customer Subscriptions
 * lists it and a metered line picks it: in_use - a plan's line, or (Phase
 * B1) a subscription's, meters by it, so it is made inactive rather than
 * deleted.
 */
class CustomerUsageMetricResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'        => $this->id,
            'code'      => $this->code,
            'name'      => $this->name,
            'unit'      => $this->unit,
            'is_active' => $this->is_active,
            'in_use'    => (bool) ($this->in_use || $this->on_subscriptions),
        ];
    }
}
