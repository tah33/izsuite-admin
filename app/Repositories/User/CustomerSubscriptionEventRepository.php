<?php

namespace App\Repositories\User;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\User;

/**
 * A customer subscription's history (Doc 20 Phase D1): each step kept as it
 * happened, never changed.
 */
class CustomerSubscriptionEventRepository
{
    /** $subscription moved from $from to its status now, on the business's day $on - by $user, or the schedule. */
    public function record(CustomerSubscription $subscription, string $event, ?string $from, string $on, ?string $note, ?User $user): CustomerSubscriptionEvent
    {
        $entry = new CustomerSubscriptionEvent([
            'customer_subscription_id' => $subscription->id,
            'event'                    => $event,
            'from_status'              => $from,
            'to_status'                => $subscription->status,
            'effective_on'             => $on,
            'note'                     => $note,
            'user_id'                  => $user?->id,
        ]);

        $entry->workspace_id = $subscription->workspace_id;
        $entry->save();

        return $entry;
    }
}
