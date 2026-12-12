<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a plan change starts from (Doc 20 Phase E3a): the plans a
 * subscription may move to - each at its current version, whose lines the
 * form then shows - whether the customer's confirmation is needed, and the
 * business's today. Phase E3b: how each is billed - its interval and timing.
 */
class CustomerSubscriptionPlanChangeOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'plans'        => $this->resource['plans']->map(fn ($plan) => [
                'id'      => $plan->id,
                'code'    => $plan->code,
                'name'    => $plan->name,
                'version' => (int) $plan->version,
                'interval_count' => (int) $plan->interval_count,
                'interval_unit'  => $plan->interval_unit,
                'timing'         => $plan->timing,
            ])->values()->all(),
            'confirmation' => $this->resource['confirmation'],
            'today'        => $this->resource['today'],
        ];
    }
}
