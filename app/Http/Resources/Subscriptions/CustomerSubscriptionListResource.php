<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\User\CustomerSubscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A row of the Subscriptions page (Doc 20 Phase B1): its customer and plan, what each period comes to - with usage on top or not - and when it is next invoiced. */
class CustomerSubscriptionListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'number'            => $this->number,
            'customer'          => $this->contact?->name,
            'plan'              => $this->plan ? "{$this->plan->name} ({$this->plan->code})" : null,
            'status'            => $this->status,
            'dunning'           => $this->dunning,
            'currency'          => $this->currency,
            'interval_count'    => $this->interval_count,
            'interval_unit'     => $this->interval_unit,
            'amount'            => $this->amount,
            'has_usage'         => (bool) $this->has_usage,
            'next_invoice_date' => $this->next_invoice_date?->toDateString(),
            'trial_end_date'    => $this->trial_end_date?->toDateString(),
            // Phase E1: the day it is cancelled from, and its timing - whether its next invoice still comes.
            'cancels_on'        => $this->cancels_on?->toDateString(),
            'timing'            => $this->timing,
            // Phase E2a: paused, its billing meanwhile - stopped: no next invoice till it resumes - and the day it resumes.
            'pause'             => $this->status === CustomerSubscription::PAUSED && $this->pause
                ? ['billing' => $this->pause->billing, 'resumes_on' => $this->pause->resumes_on?->toDateString()] : null,
        ];
    }
}
