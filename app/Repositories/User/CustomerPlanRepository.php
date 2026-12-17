<?php

namespace App\Repositories\User;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanLine;
use App\Models\User\CustomerPlanVersion;
use App\Models\User\CustomerUsageMetric;
use App\Models\User\Item;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;

/**
 * Subscription plans (Doc 20 Phases A1 and A2) belong to one business: every
 * lookup is scoped to it, so another business's plan is simply not found.
 */
class CustomerPlanRepository
{
    private const SHOWN_WITH = [
        'lines.item:id,name,is_active', 'lines.usageMetric:id,name,unit,is_active',
        'addons.item:id,name,is_active', 'addons.usageMetric:id,name,unit,is_active',
        'versions.creator:id,first_name,last_name',
    ];

    /**
     * The Plans page, by name: searched by name or code, filtered by status -
     * every one but the archived when none is asked for - each with whether
     * a line of it is metered.
     */
    public function paginateFor(Workspace $workspace, array $filters, int $perPage): LengthAwarePaginator
    {
        $status = $filters['status'] ?? null;

        return CustomerPlan::query()
            ->select(['id', 'code', 'name', 'status', 'billing_model', 'currency', 'interval_count', 'interval_unit', 'timing', 'amount', 'one_time_amount', 'trial_days', 'version'])
            ->withExists(['lines as has_usage' => fn (Builder $query) => $query->where('billing_model', CustomerPlan::METERED)])
            ->where('workspace_id', $workspace->id)
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")))
            ->when($status, fn (Builder $query) => $query->where('status', $status), fn (Builder $query) => $query->where('status', '!=', CustomerPlan::ARCHIVED))
            ->when($filters['billing_model'] ?? null, fn (Builder $query, string $model) => $query->where('billing_model', $model))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($perPage);
    }

    public function findFor(Workspace $workspace, int $id): ?CustomerPlan
    {
        return CustomerPlan::query()->where('workspace_id', $workspace->id)->with(self::SHOWN_WITH)->find($id);
    }

    /** Doc 21 Phase B3a: the business's plans past their draft, by name - what an audience's rule picks from. */
    public function listFor(Workspace $workspace): Collection
    {
        return CustomerPlan::query()->where('workspace_id', $workspace->id)->where('status', '!=', CustomerPlan::DRAFT)->orderBy('name')->orderBy('id')->get(['id', 'name', 'status']);
    }

    public function loadShown(CustomerPlan $plan): CustomerPlan
    {
        return $plan->load(self::SHOWN_WITH);
    }

    /** Made for the business, so its workspace is never read from $data. */
    public function create(Workspace $workspace, array $data): CustomerPlan
    {
        $plan               = new CustomerPlan($data);
        $plan->workspace_id = $workspace->id;
        $plan->save();

        return $plan;
    }

    public function update(CustomerPlan $plan, array $data): CustomerPlan
    {
        $plan->update($data);

        return $plan;
    }

    /**
     * Its lines and add-ons as given. One sent with its id is changed where
     * it is - a line may become an add-on, or an add-on a line - another is
     * added, and the plan's others go.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public function replaceLines(CustomerPlan $plan, array $lines): void
    {
        $saved = $plan->allLines()->whereIn('id', array_filter(array_column($lines, 'id')))->get()->keyBy('id');

        $plan->allLines()->whereNotIn('id', $saved->keys()->all())->delete();

        foreach ($lines as $line) {
            $id     = $line['id'] ?? null;
            $fields = Arr::except($line, 'id');

            // An id sent twice is the first one's; the second is added. Saved as a model, its tiers are cast.
            if ($id !== null && $saved->has($id)) {
                $saved->pull($id)->update($fields);
            } else {
                $plan->allLines()->create($fields);
            }
        }

        $plan->unsetRelation('lines')->unsetRelation('addons')->unsetRelation('allLines');
    }

    /** Its lines and add-ons by id, as saved now: what one sent back with its id had. */
    public function linesOf(CustomerPlan $plan): Collection
    {
        return $plan->allLines()->get()->keyBy('id');
    }

    public function delete(CustomerPlan $plan): void
    {
        $plan->delete();
    }

    public function codeTaken(Workspace $workspace, string $code, ?int $except = null): bool
    {
        return CustomerPlan::query()->where('workspace_id', $workspace->id)->where('code', $code)->when($except, fn (Builder $query, int $id) => $query->whereKeyNot($id))->exists();
    }

    /**
     * The business's items among $ids, by id, with what a plan line needs of
     * each: its name, whether it is active and sold, and its sales price.
     *
     * @param  list<int>  $ids
     */
    public function itemsFor(Workspace $workspace, array $ids): Collection
    {
        return Item::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids)->get(['id', 'name', 'is_active', 'usage', 'sale_price'])->keyBy('id');
    }

    /**
     * The business's usage metrics among $ids, by id, with their names and
     * whether each is active.
     *
     * @param  list<int>  $ids
     */
    public function metricsFor(Workspace $workspace, array $ids): Collection
    {
        return CustomerUsageMetric::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids)->get(['id', 'name', 'is_active'])->keyBy('id');
    }

    public function addVersion(CustomerPlan $plan, int $version, array $snapshot, ?int $userId): CustomerPlanVersion
    {
        return $plan->versions()->create(['version' => $version, 'snapshot' => $snapshot, 'created_by' => $userId]);
    }

    /** Its newest version, null before it was ever active. */
    public function latestVersion(CustomerPlan $plan): ?CustomerPlanVersion
    {
        return $plan->versions()->first();
    }

    public function findVersion(CustomerPlan $plan, int $version): ?CustomerPlanVersion
    {
        return $plan->versions()->with('creator:id,first_name,last_name')->where('version', $version)->first();
    }

    /**
     * Doc 20 Phase I4a: $workspace's plans a catalog product may sell, by
     * name - active, billed in advance, without a trial - and $ownId, the
     * one it sells now, whatever it has become; each with its lines, to tell
     * a metered one.
     */
    public function sellableOnline(Workspace $workspace, ?int $ownId): Collection
    {
        return CustomerPlan::query()
            ->where('workspace_id', $workspace->id)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $sold) => $sold->where('status', CustomerPlan::ACTIVE)->where('timing', CustomerPlan::IN_ADVANCE)->where(fn (Builder $trial) => $trial->whereNull('trial_days')->orWhere('trial_days', 0)))
                ->when($ownId, fn (Builder $own, int $id) => $own->orWhere('id', $id)))
            ->with('lines:id,customer_plan_id,billing_model,is_addon')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /** Whether any plan has a line of $item: then the item is deactivated rather than deleted. */
    public function usesItem(Item $item): bool
    {
        return CustomerPlanLine::query()->where('item_id', $item->id)->exists();
    }
}
