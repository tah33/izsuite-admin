<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\SalesTeam;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a subscription's form starts from (Doc 20 Phases B1 and B2): the
 * plans it may take - each with its status, currency, interval, timing,
 * current version and payment terms - how a new subscription's invoices are
 * made, the business's today, and the people and sales teams it may name -
 * and (Phase I2a) the customer a new one is for, opened from their page;
 * (Phase I2b) what a quotation or sales order it is made from carries to it.
 */
class CustomerSubscriptionOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'plans'          => $this->resource['plans']->map(fn (CustomerPlan $plan) => [
                'id'             => $plan->id,
                'code'           => $plan->code,
                'name'           => $plan->name,
                'status'         => $plan->status,
                'currency'       => $plan->currency,
                'interval_count' => $plan->interval_count,
                'interval_unit'  => $plan->interval_unit,
                'timing'         => $plan->timing,
                'version'        => $plan->version,
                'payment_terms'  => $plan->payment_terms,
                'trial_days'     => $plan->trial_days,
            ])->values()->all(),
            'invoice_method' => $this->resource['invoice_method'],
            'today'          => $this->resource['today'],
            'people'         => $this->resource['people']->values()->all(),
            'teams'          => $this->resource['teams']->map(fn (SalesTeam $team) => ['id' => $team->id, 'name' => $team->name])->values()->all(),
            'customer'       => $this->resource['customer'],
            'source'         => $this->resource['source'],
            'opportunity'    => $this->resource['opportunity'],
        ];
    }
}
