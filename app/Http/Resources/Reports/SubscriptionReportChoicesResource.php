<?php

namespace App\Http\Resources\Reports;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Subscriptions' report choices (Doc 20 Phase J1): each plan by its name and code - "Gold (GOLD)". */
class SubscriptionReportChoicesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'plans' => $this->resource['plans']->map(fn ($plan) => ['id' => $plan->id, 'name' => $plan->code ? "{$plan->name} ({$plan->code})" : $plan->name])->values(),
        ];
    }
}
