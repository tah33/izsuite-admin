<?php

namespace App\Repositories\User;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\User;
use Illuminate\Support\Str;

/**
 * A customer subscription's history (Doc 20 Phase D1): each step kept as it
 * happened, never changed.
 */
class CustomerSubscriptionEventRepository
{
    /** $subscription moved from $from to its status now, on the business's day $on - by $user, or the schedule. */
    public function record(CustomerSubscription $subscription, string $event, ?string $from, string $on, ?string $note, ?User $user, bool $byCustomer = false): CustomerSubscriptionEvent
    {
        $entry = new CustomerSubscriptionEvent([
            'customer_subscription_id' => $subscription->id,
            'event'                    => $event,
            'from_status'              => $from,
            'to_status'                => $subscription->status,
            'effective_on'             => $on,
            // At most its column's 500 characters: one longer - what happened, then why in someone's words - cut with "…" (Doc 20 Phase G3b).
            'note'                     => $note === null ? null : Str::limit($note, 499, '…'),
            'user_id'                  => $user?->id,
            // Doc 20 Phase H2b: by no member, but its customer, from their portal.
            'by_customer'              => $byCustomer,
        ]);

        $entry->workspace_id = $subscription->workspace_id;
        $entry->save();

        return $entry;
    }
}
