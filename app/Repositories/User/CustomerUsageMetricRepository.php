<?php

namespace App\Repositories\User;

use App\Models\User\CustomerUsageMetric;
use App\Models\User\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Settings → Customer Subscriptions' usage metrics (Doc 20 Phase A2) belong
 * to one business: every lookup is scoped to it.
 */
class CustomerUsageMetricRepository
{
    /** Every one, by name, each with whether a plan's line meters by it (in_use) and a subscription's (on_subscriptions). */
    public function listFor(Workspace $workspace): Collection
    {
        return CustomerUsageMetric::query()->where('workspace_id', $workspace->id)->withExists(['planLines as in_use', 'subscriptionLines as on_subscriptions'])->orderBy('name')->orderBy('id')->get();
    }

    public function findFor(Workspace $workspace, int $id): ?CustomerUsageMetric
    {
        return CustomerUsageMetric::query()->where('workspace_id', $workspace->id)->find($id);
    }

    /** Phase F2: the business's metrics among $ids, by id. */
    public function findManyFor(Workspace $workspace, array $ids): \Illuminate\Support\Collection
    {
        return $ids === [] ? collect() : CustomerUsageMetric::query()->where('workspace_id', $workspace->id)->whereIn('id', array_unique($ids))->get(['id', 'code', 'name', 'unit'])->keyBy('id');
    }

    /** Made for the business, so its workspace is never read from $data. */
    public function create(Workspace $workspace, array $data): CustomerUsageMetric
    {
        $metric               = new CustomerUsageMetric($data);
        $metric->workspace_id = $workspace->id;
        $metric->save();

        return $metric;
    }

    public function update(CustomerUsageMetric $metric, array $data): CustomerUsageMetric
    {
        $metric->update($data);

        return $metric;
    }

    public function delete(CustomerUsageMetric $metric): void
    {
        $metric->delete();
    }

    /** $metric with whether a plan's line meters by it (in_use) and a subscription's (on_subscriptions). */
    public function withUse(CustomerUsageMetric $metric): CustomerUsageMetric
    {
        return $metric->loadExists(['planLines as in_use', 'subscriptionLines as on_subscriptions']);
    }

    public function inUse(CustomerUsageMetric $metric): bool
    {
        return $metric->planLines()->exists();
    }

    public function onSubscriptions(CustomerUsageMetric $metric): bool
    {
        return $metric->subscriptionLines()->exists();
    }

    /** Phase F1: whether usage of it is recorded. */
    public function hasUsage(CustomerUsageMetric $metric): bool
    {
        return $metric->usageRecords()->exists();
    }

    /** Doc 20 Phase F3: the business's metric coded $code - kept in capitals, so written in any case - for an import of usage. */
    public function findByCode(Workspace $workspace, string $code): ?CustomerUsageMetric
    {
        return CustomerUsageMetric::query()->where('workspace_id', $workspace->id)->where('code', mb_strtoupper(trim($code)))->first(['id', 'code', 'name', 'unit']);
    }

    public function codeTaken(Workspace $workspace, string $code, ?int $except = null): bool
    {
        return CustomerUsageMetric::query()->where('workspace_id', $workspace->id)->where('code', $code)->when($except, fn (Builder $query, int $id) => $query->whereKeyNot($id))->exists();
    }
}
