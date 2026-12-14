<?php

namespace App\Repositories\User;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerUsageRecord;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Subscriptions' usage records (Doc 20 Phase F1) belong to one business:
 * every lookup is scoped to it - and, through each one's subscription, to
 * the user's locations.
 */
class CustomerUsageRecordRepository
{
    /** What the Usage page shows with each. */
    private const SHOWN = [
        'subscription:id,number,contact_id,location_id', 'subscription.contact:id,name', 'metric:id,code,name,unit',
        'recorder:id,first_name,last_name', 'approver:id,first_name,last_name', 'closer:id,first_name,last_name',
    ];

    /**
     * The Usage page, the latest day first: searched by subscription number,
     * customer, metric or reference; filtered by status, metric and
     * subscription - at $locationIds (null: every one).
     */
    public function paginateFor(Workspace $workspace, array $filters, int $perPage, ?array $locationIds): LengthAwarePaginator
    {
        return $this->scoped($workspace, $locationIds)
            ->with(self::SHOWN)
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                ->whereHas('subscription', fn (Builder $query) => $query->where('number', 'like', "%{$search}%")
                    ->orWhereHas('contact', fn (Builder $query) => $query->where('name', 'like', "%{$search}%")))
                ->orWhereHas('metric', fn (Builder $query) => $query->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"))
                ->orWhere('reference', 'like', "%{$search}%")))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['usage_metric_id'] ?? null, fn (Builder $query, $id) => $query->where('usage_metric_id', (int) $id))
            ->when($filters['subscription_id'] ?? null, fn (Builder $query, $id) => $query->where('customer_subscription_id', (int) $id))
            ->orderByDesc('used_on')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /** Usage record $id at $locationIds, held until the transaction ends - so it is never decided twice at once - with its subscription. */
    public function lockFor(Workspace $workspace, int $id, ?array $locationIds): ?CustomerUsageRecord
    {
        return $this->scoped($workspace, $locationIds)->lockForUpdate()->with(['subscription:id,number', 'metric:id,code,name,unit'])->find($id);
    }

    /** Made for $subscription's business, so its workspace and subscription are never read from $data. */
    public function create(CustomerSubscription $subscription, array $data): CustomerUsageRecord
    {
        $record                           = new CustomerUsageRecord($data);
        $record->workspace_id             = $subscription->workspace_id;
        $record->customer_subscription_id = $subscription->id;
        $record->save();

        return $record;
    }

    public function update(CustomerUsageRecord $record, array $data): CustomerUsageRecord
    {
        $record->update($data);

        return $record;
    }

    /** Its next number: one past its subscription's highest - read inside the transaction holding the subscription. */
    public function nextNumberOf(CustomerSubscription $subscription): int
    {
        return (int) $subscription->usageRecords()->max('number') + 1;
    }

    /** $subscription's usage of metric $metricId with $reference that counts - pending or approved. None: it is free. */
    public function withReference(CustomerSubscription $subscription, int $metricId, string $reference): ?CustomerUsageRecord
    {
        return $subscription->usageRecords()
            ->where('usage_metric_id', $metricId)
            ->where('reference', $reference)
            ->whereIn('status', CustomerUsageRecord::COUNTING)
            ->first();
    }

    /**
     * $subscription's usage that counts - pending or approved - from $from to
     * $until: each one's day, metric, status and quantity, the earliest
     * first. Summed by whoever reads them, to the third place.
     *
     * @return Collection<int, CustomerUsageRecord>
     */
    public function countingOf(CustomerSubscription $subscription, string $from, string $until): Collection
    {
        return $subscription->usageRecords()
            ->whereIn('status', CustomerUsageRecord::COUNTING)
            ->whereBetween('used_on', [$from, $until])
            ->orderBy('used_on')
            ->orderBy('id')
            ->get(['id', 'used_on', 'usage_metric_id', 'status', 'quantity']);
    }

    /** The first and last days of $subscription's usage that counts - none recorded: nulls. */
    public function daysOf(CustomerSubscription $subscription): array
    {
        $days = $subscription->usageRecords()->toBase()->whereIn('status', CustomerUsageRecord::COUNTING)
            ->selectRaw('MIN(used_on) as first_day, MAX(used_on) as last_day')->first();

        return [$days?->first_day, $days?->last_day];
    }

    public function loadShown(CustomerUsageRecord $record): CustomerUsageRecord
    {
        return $record->load(self::SHOWN);
    }

    private function scoped(Workspace $workspace, ?array $locationIds): Builder
    {
        return CustomerUsageRecord::query()
            ->where('workspace_id', $workspace->id)
            ->when($locationIds !== null, fn (Builder $query) => $query->whereHas('subscription', fn (Builder $query) => $query->whereIn('location_id', $locationIds)));
    }
}
