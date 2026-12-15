<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Workspace;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Subscriptions Overview's and the Dashboard's Subscriptions card's
 * queries (Doc 20 sections 20.4 and 20.32 - Phase I1): the business's
 * subscriptions at $locationIds - every location, for null - as they stand
 * now and as they began and ended in a period, and the invoices they made.
 */
class CustomerSubscriptionOverviewRepository
{
    /** What a subscription's MRR is worked out from. */
    private const PRICED = ['customer_subscriptions.id', 'customer_subscriptions.currency', 'customer_subscriptions.amount', 'customer_subscriptions.interval_unit', 'customer_subscriptions.interval_count'];

    /** Running and billed: active - Past Due among them - or their cancellation to come. */
    private const RUNNING = [CustomerSubscription::ACTIVE, CustomerSubscription::CANCELLATION_SCHEDULED];

    /**
     * The subscriptions billed now, each with its plan: running, or paused
     * with their billing going on - not suspended, nor paused with it stopped.
     * Phase I2a: customer $contactId's alone, for their contact page.
     */
    public function billing(Workspace $workspace, ?array $locationIds, ?int $contactId = null): Collection
    {
        return $this->at($workspace, $locationIds)
            ->when($contactId !== null, fn (Builder $query) => $query->where('customer_subscriptions.contact_id', $contactId))
            ->leftJoin('customer_plans', 'customer_plans.id', '=', 'customer_subscriptions.customer_plan_id')
            ->where(fn (Builder $query) => $query->whereIn('customer_subscriptions.status', self::RUNNING)
                ->orWhere(fn (Builder $paused) => $paused->where('customer_subscriptions.status', CustomerSubscription::PAUSED)
                    ->where(fn (Builder $dunning) => $dunning->whereNull('customer_subscriptions.dunning')->orWhere('customer_subscriptions.dunning', '!=', CustomerSubscription::SUSPENDED))
                    ->whereExists(fn (Builder $pause) => $pause->selectRaw('1')->from('customer_subscription_pauses')
                        ->whereColumn('customer_subscription_pauses.customer_subscription_id', 'customer_subscriptions.id')
                        ->whereNull('customer_subscription_pauses.resumed_on')
                        ->where('customer_subscription_pauses.billing', CustomerSubscriptionPause::CONTINUE))))
            ->get([...self::PRICED, 'customer_subscriptions.customer_plan_id', 'customer_plans.name as plan']);
    }

    /**
     * How many stand so now: running (to be cancelled and Past Due among
     * them), to be cancelled, in a trial, paused (suspended apart), Past Due,
     * and suspended - as the Subscriptions page's filters count them.
     *
     * @return array{running: int, ending: int, trialing: int, paused: int, past_due: int, suspended: int}
     */
    public function standing(Workspace $workspace, ?array $locationIds): array
    {
        $status = 'customer_subscriptions.status';
        $dunning = 'customer_subscriptions.dunning';
        $row = $this->at($workspace, $locationIds)->selectRaw(
            "sum(case when {$status} in (?, ?) then 1 else 0 end) as running, "
            ."sum(case when {$status} = ? then 1 else 0 end) as ending, "
            ."sum(case when {$status} = ? then 1 else 0 end) as trialing, "
            ."sum(case when {$status} = ? and ({$dunning} is null or {$dunning} != ?) then 1 else 0 end) as paused, "
            ."sum(case when {$status} = ? and {$dunning} = ? then 1 else 0 end) as past_due, "
            ."sum(case when {$status} = ? and {$dunning} = ? then 1 else 0 end) as suspended",
            [
                ...self::RUNNING, CustomerSubscription::CANCELLATION_SCHEDULED, CustomerSubscription::TRIALING,
                CustomerSubscription::PAUSED, CustomerSubscription::SUSPENDED,
                CustomerSubscription::ACTIVE, CustomerSubscription::PAST_DUE,
                CustomerSubscription::PAUSED, CustomerSubscription::SUSPENDED,
            ],
        )->first();

        return array_map(fn ($count) => (int) $count, (array) $row);
    }

    /** Those made active from $start to $end - by hand, or as their trial ended - for what they add. */
    public function activated(Workspace $workspace, CarbonImmutable $start, CarbonImmutable $end, ?array $locationIds): Collection
    {
        return $this->at($workspace, $locationIds)
            ->whereBetween('customer_subscriptions.activated_at', [$start, $end])
            ->get([...self::PRICED, 'customer_subscriptions.trial_started_at']);
    }

    /** How many trials began from $start to $end. */
    public function trialsBegun(Workspace $workspace, CarbonImmutable $start, CarbonImmutable $end, ?array $locationIds): int
    {
        return $this->at($workspace, $locationIds)->whereBetween('customer_subscriptions.trial_started_at', [$start, $end])->count();
    }

    /**
     * Those that ended from $start to $end - cancelled or expired - having
     * been active: a trial that ends without becoming so is not churn.
     */
    public function ended(Workspace $workspace, CarbonImmutable $start, CarbonImmutable $end, ?array $locationIds): Collection
    {
        return $this->at($workspace, $locationIds)
            ->whereIn('customer_subscriptions.status', [CustomerSubscription::CANCELLED, CustomerSubscription::EXPIRED])
            ->whereNotNull('customer_subscriptions.activated_at')
            ->whereBetween('customer_subscriptions.ended_at', [$start, $end])
            ->get([...self::PRICED, 'customer_subscriptions.status']);
    }

    /** How many were active as $start began: made active before it, and not ended by then. */
    public function activeAt(Workspace $workspace, CarbonImmutable $start, ?array $locationIds): int
    {
        return $this->at($workspace, $locationIds)
            ->where('customer_subscriptions.activated_at', '<', $start)
            ->where(fn (Builder $query) => $query->whereNull('customer_subscriptions.ended_at')->orWhere('customer_subscriptions.ended_at', '>=', $start))
            ->count();
    }

    /**
     * The invoices the Subscriptions app ($appId) made - for billing periods,
     * changes and the rest - issued with their days from $fromDate to
     * $toDate: how many, and their total at the base-currency value each
     * kept, as a sale counts.
     *
     * @return array{count: int, total: string}
     */
    public function invoiced(Workspace $workspace, string $fromDate, string $toDate, ?array $locationIds, int $appId): array
    {
        $row = DB::table('sales_documents')
            ->where('workspace_id', $workspace->id)
            ->where('source_app_id', $appId)
            ->where('type', DocumentType::Invoice->value)
            ->where('status', SalesDocumentStatus::Issued->value)
            ->whereBetween('document_date', [$fromDate, $toDate])
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('location_id', $locationIds))
            ->selectRaw('count(*) as invoices, coalesce(sum(base_grand_total), 0) as total')
            ->first();

        return ['count' => (int) ($row->invoices ?? 0), 'total' => Decimal::round(Decimal::of($row->total ?? '0'))];
    }

    /** How many billing periods missed - their day passed while they could not be made - were made from $fromDate to $toDate (20.12's catch-up). */
    public function caughtUp(Workspace $workspace, string $fromDate, string $toDate, ?array $locationIds): int
    {
        return $this->at($workspace, $locationIds)
            ->join('customer_subscription_periods', 'customer_subscription_periods.customer_subscription_id', '=', 'customer_subscriptions.id')
            ->where('customer_subscription_periods.late', true)
            ->whereDate('customer_subscription_periods.invoiced_on', '>=', $fromDate)
            ->whereDate('customer_subscription_periods.invoiced_on', '<=', $toDate)
            ->count();
    }

    /**
     * The billing periods whose invoice failed and waits to be made again:
     * how many, and the $limit due first, each with its subscription, its
     * customer and why.
     *
     * @return array{count: int, periods: Collection}
     */
    public function failed(Workspace $workspace, ?array $locationIds, int $limit): array
    {
        $query = CustomerSubscriptionPeriod::query()
            ->where('status', CustomerSubscriptionPeriod::FAILED)
            ->whereHas('subscription', fn (EloquentBuilder $subscription) => $subscription->where('workspace_id', $workspace->id)
                ->when($locationIds !== null, fn (EloquentBuilder $at) => $at->whereIn('location_id', $locationIds)));

        return [
            'count'   => (clone $query)->count(),
            'periods' => $limit > 0
                ? $query->with(['subscription:id,number,contact_id', 'subscription.contact:id,name', 'billedChanges:id,billed_period_id,number'])
                    ->orderBy('bill_on')->orderBy('id')->limit($limit)->get()
                : collect(),
        ];
    }

    /**
     * The active subscriptions whose term ends from $fromDate to $toDate:
     * how many, and the $limit soonest, each with its customer and plan, and
     * whether it renews.
     *
     * @return array{count: int, subscriptions: Collection}
     */
    public function renewing(Workspace $workspace, string $fromDate, string $toDate, ?array $locationIds, int $limit): array
    {
        $query = $this->at($workspace, $locationIds)
            ->where('customer_subscriptions.status', CustomerSubscription::ACTIVE)
            ->whereDate('customer_subscriptions.renews_on', '>=', $fromDate)
            ->whereDate('customer_subscriptions.renews_on', '<=', $toDate);

        return [
            'count'         => (clone $query)->count(),
            'subscriptions' => $query->leftJoin('contacts', 'contacts.id', '=', 'customer_subscriptions.contact_id')
                ->leftJoin('customer_plans', 'customer_plans.id', '=', 'customer_subscriptions.customer_plan_id')
                ->orderBy('customer_subscriptions.renews_on')->orderBy('customer_subscriptions.id')->limit($limit)
                ->get(['customer_subscriptions.id', 'customer_subscriptions.number', 'contacts.name as customer', 'customer_plans.name as plan',
                    'customer_subscriptions.renews_on', 'customer_subscriptions.renewal', 'customer_subscriptions.renewed_term', 'customer_subscriptions.term_number']),
        ];
    }

    /**
     * Those Past Due now, or suspended for it: how many, and the $limit
     * longest overdue, each with its customer and the day it became Past Due.
     *
     * @return array{count: int, subscriptions: Collection}
     */
    public function pastDue(Workspace $workspace, ?array $locationIds, int $limit): array
    {
        $query = $this->at($workspace, $locationIds)->where(fn (Builder $query) => $query
            ->where(fn (Builder $due) => $due->where('customer_subscriptions.status', CustomerSubscription::ACTIVE)->where('customer_subscriptions.dunning', CustomerSubscription::PAST_DUE))
            ->orWhere(fn (Builder $suspended) => $suspended->where('customer_subscriptions.status', CustomerSubscription::PAUSED)->where('customer_subscriptions.dunning', CustomerSubscription::SUSPENDED)));

        return [
            'count'         => (clone $query)->count(),
            'subscriptions' => $query->leftJoin('contacts', 'contacts.id', '=', 'customer_subscriptions.contact_id')
                ->orderBy('customer_subscriptions.past_due_on')->orderBy('customer_subscriptions.id')->limit($limit)
                ->get(['customer_subscriptions.id', 'customer_subscriptions.number', 'contacts.name as customer', 'customer_subscriptions.past_due_on', 'customer_subscriptions.dunning']),
        ];
    }

    /** The business's subscriptions at $locationIds (any, for null). */
    private function at(Workspace $workspace, ?array $locationIds): Builder
    {
        return DB::table('customer_subscriptions')->where('customer_subscriptions.workspace_id', $workspace->id)
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('customer_subscriptions.location_id', $locationIds));
    }
}
