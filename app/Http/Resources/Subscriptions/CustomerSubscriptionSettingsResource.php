<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Settings → Customer Subscriptions (Doc 20 Phase A1), as its form shows and saves them. */
class CustomerSubscriptionSettingsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'subscription_prefix'    => $this->subscription_prefix,
            'default_interval_count' => (int) $this->default_interval_count,
            'default_interval_unit'  => $this->default_interval_unit,
            'default_timing'         => $this->default_timing,
        ];
    }
}
