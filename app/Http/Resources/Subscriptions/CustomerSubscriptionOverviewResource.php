<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Customer Subscriptions now and in a period (Doc 20 Phase I1), as its
 * Overview and the Dashboard's Subscriptions card show them -
 * CustomerSubscriptionOverviewService::figures(): MRR and ARR in the base
 * currency; how many run, are to be cancelled, paused, in a trial, Past Due
 * and suspended; those made active and ended in the period, with the MRR
 * each adds or takes and the churn rate; the invoices issued and missed
 * periods caught up; the failed invoices; the top plans. The Overview's days
 * too, and its lists: terms ending soon, the longest Past Due, the failed
 * invoices.
 */
class CustomerSubscriptionOverviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $figures  = $this->resource;
        $lists    = $figures['lists'];
        $standing = $figures['standing'];

        return [
            // The Overview's days; the Dashboard has its own.
            ...($lists ? ['from' => $figures['from'], 'to' => $figures['to']] : []),
            'currency'  => $figures['currency'],
            'mrr'       => $figures['mrr'],
            'running'   => ['count' => $standing['running'], 'ending' => $standing['ending'], 'paused' => $standing['paused']],
            'trials'    => ['count' => $standing['trialing'], 'begun' => $figures['activated']['trials'], 'converted' => $figures['activated']['converted']],
            'past_due'  => [
                'count'     => $standing['past_due'],
                'suspended' => $standing['suspended'],
                ...($lists ? ['listed' => $figures['past_due']['count'], 'subscriptions' => $figures['past_due']['subscriptions']->map(fn ($row) => [
                    'id'          => (int) $row->id,
                    'number'      => $row->number,
                    'customer'    => $row->customer,
                    'past_due_on' => $row->past_due_on ? substr((string) $row->past_due_on, 0, 10) : null,
                    'suspended'   => $row->dunning === CustomerSubscription::SUSPENDED,
                ])->values()->all()] : []),
            ],
            'activated' => ['count' => $figures['activated']['count'], 'mrr' => $figures['activated']['mrr']],
            'ended'     => $figures['ended'],
            'invoiced'  => $figures['invoiced'],
            'failed'    => [
                'count' => $figures['failed']['count'],
                ...($lists ? ['periods' => $figures['failed']['periods']->map(fn (CustomerSubscriptionPeriod $period) => [
                    'id'              => $period->id,
                    'subscription_id' => $period->customer_subscription_id,
                    'reference'       => "{$period->subscription?->number}/{$period->label()}",
                    'customer'        => $period->subscription?->contact?->name,
                    'bill_on'         => $period->bill_on?->toDateString(),
                    'attempts'        => $period->attempts,
                    'note'            => $period->note,
                ])->values()->all()] : []),
            ],
            ...($lists ? ['renewing' => [
                'count'         => $figures['renewing']['count'],
                'subscriptions' => $figures['renewing']['subscriptions']->map(fn ($row) => [
                    'id'        => (int) $row->id,
                    'number'    => $row->number,
                    'customer'  => $row->customer,
                    'plan'      => $row->plan,
                    'renews_on' => substr((string) $row->renews_on, 0, 10),
                    'renewal'   => $this->renewal($row),
                ])->values()->all(),
            ]] : []),
            'top_plans' => $figures['top_plans'],
        ];
    }

    /** What its term's end brings: renewed by itself, as confirmed, waiting to be confirmed, or its end. */
    private function renewal(object $row): string
    {
        return match ($row->renewal) {
            CustomerPlan::RENEWAL_AUTOMATIC => 'automatic',
            CustomerPlan::RENEWAL_MANUAL    => $row->renewed_term !== null && (int) $row->renewed_term === (int) $row->term_number ? 'confirmed' : 'unconfirmed',
            default                         => 'ends',
        };
    }
}
