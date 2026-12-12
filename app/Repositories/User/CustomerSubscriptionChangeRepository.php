<?php

namespace App\Repositories\User;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Workspace;
use Illuminate\Support\Collection;

/** Changes of an active subscription's quantities and add-ons (Doc 20 Phase D2b) - and (Phase E3a) of its plan. */
class CustomerSubscriptionChangeRepository
{
    /** The number its next change takes: from 1. Read under its subscription's lock, it is its own. */
    public function nextNumberOf(CustomerSubscription $subscription): int
    {
        return (int) CustomerSubscriptionChange::query()->where('customer_subscription_id', $subscription->id)->max('number') + 1;
    }

    /** Made for its subscription, so its workspace is never read from $data. */
    public function create(CustomerSubscription $subscription, array $data): CustomerSubscriptionChange
    {
        $change                           = new CustomerSubscriptionChange($data);
        $change->workspace_id             = $subscription->workspace_id;
        $change->customer_subscription_id = $subscription->id;
        $change->save();

        return $change;
    }

    public function update(CustomerSubscriptionChange $change, array $data): CustomerSubscriptionChange
    {
        $change->update($data);

        return $change;
    }

    /** Its change $id, held until the transaction ends. */
    public function lockOf(CustomerSubscription $subscription, int $id): ?CustomerSubscriptionChange
    {
        return CustomerSubscriptionChange::query()->where('customer_subscription_id', $subscription->id)->lockForUpdate()->find($id);
    }

    /** Its change waiting for its next renewal - one at most. */
    public function scheduledOf(CustomerSubscription $subscription): ?CustomerSubscriptionChange
    {
        return CustomerSubscriptionChange::query()
            ->where('customer_subscription_id', $subscription->id)
            ->where('status', CustomerSubscriptionChange::SCHEDULED)
            ->orderBy('number')
            ->first();
    }

    /**
     * Its changes applied whose charges no invoice has billed yet: added to
     * its next invoice, or a one-time add-on's.
     *
     * @return Collection<int, CustomerSubscriptionChange>
     */
    public function unbilledOf(CustomerSubscription $subscription): Collection
    {
        return CustomerSubscriptionChange::query()
            ->where('customer_subscription_id', $subscription->id)
            ->where('status', CustomerSubscriptionChange::APPLIED)
            ->where('charge_amount', '>', 0)
            ->whereNull('billed_period_id')
            ->orderBy('number')
            ->get();
    }

    /** The changes whose charges $period's invoice bills - a change's own row, its one change. @return Collection<int, CustomerSubscriptionChange> */
    public function billedOn(CustomerSubscriptionPeriod $period): Collection
    {
        return CustomerSubscriptionChange::query()->where('billed_period_id', $period->id)->orderBy('number')->get();
    }

    /** Those $ids, now billed by $period's invoice. */
    public function markBilled(array $ids, CustomerSubscriptionPeriod $period): void
    {
        CustomerSubscriptionChange::query()->whereIn('id', $ids)->update(['billed_period_id' => $period->id]);
    }

    /**
     * The businesses with a change scheduled to take effect by $upTo - the
     * latest "today" any business can have.
     *
     * @return list<int>
     */
    public function dueWorkspaceIds(string $upTo): array
    {
        return CustomerSubscriptionChange::query()
            ->where('status', CustomerSubscriptionChange::SCHEDULED)
            ->where('effective_on', '<=', $upTo)
            ->distinct()
            ->orderBy('workspace_id')
            ->pluck('workspace_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return list<int> Phase E3a: $workspace's subscriptions with a plan change scheduled to take effect by its $today */
    public function planChangesDue(Workspace $workspace, string $today): array
    {
        return CustomerSubscriptionChange::query()
            ->where('workspace_id', $workspace->id)
            ->where('kind', CustomerSubscriptionChange::KIND_PLAN)
            ->where('status', CustomerSubscriptionChange::SCHEDULED)
            ->where('effective_on', '<=', $today)
            ->orderBy('customer_subscription_id')
            ->pluck('customer_subscription_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** @return list<int> $workspace's subscriptions with a change scheduled to take effect by its $today */
    public function dueSubscriptionIds(Workspace $workspace, string $today): array
    {
        return CustomerSubscriptionChange::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', CustomerSubscriptionChange::SCHEDULED)
            ->where('effective_on', '<=', $today)
            ->orderBy('customer_subscription_id')
            ->pluck('customer_subscription_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
