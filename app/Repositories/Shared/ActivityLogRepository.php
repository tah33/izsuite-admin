<?php

namespace App\Repositories\Shared;

use App\Models\Shared\ActivityLog;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\QueryFilters\ActionFilter;
use App\QueryFilters\DateRangeFilter;
use App\QueryFilters\SearchFilter;
use App\QueryFilters\UserIdFilter;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pipeline\Pipeline;

class ActivityLogRepository
{
    /**
     * Requests that changed nothing - totals and prices worked out, a quote, a
     * preview, a notification read - by route name. Each left a raw line ("POST
     * api/v1/sales/calculate completed with status 200") until its route was
     * marked `unlogged` (SkipActivityLog). Those lines are kept, but not shown.
     */
    private const CHANGED_NOTHING = [
        'api.sales.calculate',
        'api.sales.prices',
        'api.sales.credit-notes.calculate',
        'api.purchases.calculate',
        'api.expenses.calculate',
        'api.ecommerce.orders.delivery.quote',
        'api.ecommerce.orders.refund.quote',
        'api.marketing.templates.preview',
        'api.business-settings.templates.preview',
        'api.notifications.read',
        'api.notifications.read-all',
        'api.subscription.card.checkout',
        'api.subscription.card.setup',
    ];

    /**
     * One business's activity, newest first (Settings > Security & Audit):
     * searched by what was done, narrowed to a user, a date range, or the
     * entries that recorded changes.
     */
    public function paginateForWorkspace(Workspace $workspace, array $filters, int $perPage): LengthAwarePaginator
    {
        return app(Pipeline::class)
            ->send($this->shownTo($workspace)->with('user'))
            ->through([
                new UserIdFilter($filters['user_id'] ?? null),
                new DateRangeFilter($filters['date_from'] ?? null, $filters['date_to'] ?? null),
                new SearchFilter($filters['search'] ?? null, columns: ['description']),
            ])
            ->thenReturn()
            ->when($filters['changes_only'] ?? false, fn ($query) => $query->whereNotNull('properties->changes'))
            ->latest('id')
            ->paginate($perPage);
    }

    /** Whoever appears in a business's activity, for its user filter. */
    public function usersFor(Workspace $workspace): Collection
    {
        return User::whereIn('id', $this->shownTo($workspace)->whereNotNull('user_id')->select('user_id'))
            ->orderBy('first_name')
            ->orderBy('id')
            ->get();
    }

    /** The entries $workspace sees: its own, less the raw lines of requests that changed nothing. */
    private function shownTo(Workspace $workspace): Builder
    {
        // Entries without these properties are kept by asking for their null: in SQL, null is not "other than" anything.
        return ActivityLog::where('workspace_id', $workspace->id)->where(fn (Builder $query) => $query
            ->whereNull('properties->source')
            ->orWhere('properties->source', '!=', 'api_auto')
            ->orWhereNull('properties->route_name')
            ->orWhereNotIn('properties->route_name', self::CHANGED_NOTHING));
    }

    /**
     * Get paginated activity logs with filters.
     */
    public function getPaginated(array $filters = [], int $perPage = 10): LengthAwarePaginator
    {
        return app(Pipeline::class)
            ->send(ActivityLog::with('user'))
            ->through([
                new UserIdFilter($filters['user_id'] ?? null),
                new ActionFilter($filters['action'] ?? null),
                new DateRangeFilter($filters['date_from'] ?? null, $filters['date_to'] ?? null),
                new SearchFilter(
                    $filters['search'] ?? null,
                    columns: ['description'],
                    relations: ['user' => ['name']],
                ),
            ])
            ->thenReturn()
            ->latest()
            ->paginate(requested_per_page($perPage))
            ->withQueryString();
    }

    /**
     * Create a new activity log entry.
     */
    public function create(array $data): ActivityLog
    {
        return ActivityLog::create($data);
    }

    /**
     * Get distinct action types for the filter dropdown.
     */
    public function getDistinctActions(): array
    {
        return ActivityLog::distinct()->pluck('action')->sort()->values()->toArray();
    }
}
