<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Repositories\User\ExpenseReportRepository;
use App\Repositories\User\PurchaseReportRepository;
use App\Repositories\User\SalesReportRepository;
use App\Repositories\User\SubscriptionReportRepository;
use App\Services\Api\Subscriptions\CustomerSubscriptionMrr;
use App\Services\Reports\Concerns\GroupsByPeriod;
use App\Services\Reports\Report;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesFigures;
use App\Services\Shared\BusinessCalendar;
use App\Services\User\Apps\WorkspaceApps;
use Carbon\CarbonImmutable;

/**
 * One of Subscriptions' reports (Doc 20 section 20.35 - Phase J1), read by
 * SubscriptionReportRepository at the user's locations: its subscriptions -
 * narrowed to a location or plan - and the invoices the Subscriptions app
 * made with their credit notes, narrowed to a location. A recurring invoice
 * counts as a sale once, by its date, as every app's does; a first period
 * billed by a quotation's, sales order's or online order's invoice is that
 * app's sale, and counted there.
 */
abstract class SubscriptionReport extends Report
{
    // Its rows by period, every one of the range, or biggest first.
    use GroupsByPeriod;

    /** The note the revenue reports end with. */
    protected const ONCE = "Revenue is what the Subscriptions app invoiced - billing periods, part periods, changes, one-time charges and last usage - each invoice by its date, before tax, in the base currency at its own rate; credits are its invoices' credit notes, made by Subscriptions or in Sales, by their dates. A first period billed by a quotation's, sales order's or online order's invoice is that app's sale.";

    /** The note the MRR reports end with. */
    protected const MRR = "MRR is a subscription's recurring charges after its discount and before tax, as they come to in a month, in the base currency at today's rate - metered usage and one-time charges aside; ARR is MRR × 12. An estimate, never a sale.";

    public function __construct(
        SalesReportRepository $sales,
        SalesFigures $figures,
        ReportPeriod $period,
        PurchaseReportRepository $purchases,
        ExpenseReportRepository $expenses,
        protected SubscriptionReportRepository $reports,
        protected CustomerSubscriptionMrr $mrr,
        protected BusinessCalendar $calendar,
        protected CustomerSubscriptionSettingRepository $settings,
    ) {
        parent::__construct($sales, $figures, $period, $purchases, $expenses);
    }

    /** The period a report covers, and the plan it is narrowed to. */
    protected function scope(array $filters): string
    {
        return $this->between($filters).$this->onPlan($filters);
    }

    /** " · Gold (GOLD)", for a report narrowed to a plan. */
    protected function onPlan(array $filters): string
    {
        return isset($filters['plan']) ? ' · '.$this->planName($filters['plan']->name, $filters['plan']->code) : '';
    }

    /** "Gold (GOLD)". */
    protected function planName(?string $name, ?string $code): string
    {
        return $name === null ? 'Removed' : ($code ? "{$name} ({$code})" : $name);
    }

    /** The Subscriptions app's id, which its invoices carry - none while the business never had it. */
    protected function appId(Workspace $workspace): ?int
    {
        return WorkspaceApps::for($workspace)->row('subscriptions')?->app_id;
    }

    /** The moments the range's first day begins and its last ends, by the business's days. */
    protected function instants(Workspace $workspace, array $filters): array
    {
        $zone = $this->calendar->timezone($workspace);

        return [CarbonImmutable::parse($filters['from'], $zone)->startOfDay()->utc(), CarbonImmutable::parse($filters['to'], $zone)->endOfDay()->utc()];
    }

    /** The business's day a moment kept in UTC falls on. */
    protected function dayOf(Workspace $workspace, string $moment): string
    {
        return CarbonImmutable::parse($moment, 'UTC')->setTimezone($this->calendar->timezone($workspace))->toDateString();
    }

    /**
     * @return array{0: string, 1: string, 2: ?string} where a subscription falls grouped $by - plan, customer, location, currency
     *                                              or billing interval: its key, label and the page it opens
     */
    protected function subscriptionGroup(string $by, object $row): array
    {
        return match ($by) {
            'plan'     => ['plan:'.($row->customer_plan_id ?? 0), $this->planName($row->plan_name, $row->plan_code), $row->plan_name !== null ? "/subscriptions/plans/{$row->customer_plan_id}" : null],
            'customer' => ['customer:'.($row->contact_id ?? 0), $row->contact_name ?? 'Removed', $row->contact_name !== null ? "/contacts/{$row->contact_id}" : null],
            'location' => ['location:'.($row->location_id ?? 0), $row->location_name ?? 'No location', null],
            'currency' => ['currency:'.$row->currency, $row->currency, null],
            'interval' => ['interval:'.$row->interval_count.$row->interval_unit, $this->every((int) $row->interval_count, $row->interval_unit), null],
        };
    }

    /** "Every month", "Every 3 months". */
    protected function every(int $count, string $unit): string
    {
        $word = match ($unit) {
            CustomerPlan::UNIT_DAY  => 'day',
            CustomerPlan::UNIT_WEEK => 'week',
            CustomerPlan::UNIT_YEAR => 'year',
            default                 => 'month',
        };

        return $count > 1 ? "Every {$count} {$word}s" : "Every {$word}";
    }

    /** A cancellation's reason as written, its spaces closed up - none of none. */
    protected function cancelReason(object $row): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) $row->cancel_reason));
    }

    /** Whether the business's rules cancelled it for its overdue invoices (Doc 20 Phase G2b), its reason naming the invoice. */
    protected function overdue(object $row): bool
    {
        return $row->cancel_requested_by === 'business' && preg_match('/^Past due \d+ days: invoice /', $this->cancelReason($row)) === 1;
    }

    /** Who asked for a cancellation: the customer - in the portal or through the business - or the business, by hand or by its rules for overdue invoices. */
    protected function askedBy(object $row): string
    {
        return match (true) {
            (bool) $row->cancel_from_portal          => 'Customer, in the portal',
            $row->cancel_requested_by === 'customer' => 'Customer',
            $this->overdue($row)                     => 'Business, for overdue invoices',
            $row->cancel_requested_by === 'business' => 'Business',
            default                                  => '',
        };
    }

    /** A billing period as its subscription's page names it (Doc 20 Phase J3a): "SUB-00001/3", its third - or .../Setup, .../Partial, .../Change 2, .../Resumed or .../Usage. */
    protected function reference(object $period): string
    {
        $label = match ($period->kind) {
            CustomerSubscriptionPeriod::SETUP   => 'Setup',
            CustomerSubscriptionPeriod::PARTIAL => 'Partial',
            CustomerSubscriptionPeriod::CHANGE  => trim('Change '.$period->change_number),
            CustomerSubscriptionPeriod::RESUME  => 'Resumed',
            CustomerSubscriptionPeriod::USAGE   => 'Usage',
            default                             => (string) ((int) $period->sequence + 1),
        };

        return "{$period->number}/{$label}";
    }

    /** A business day kept as a date - "2026-12-01", whatever the database keeps with it - none of none. */
    protected function dayOn(mixed $date): ?string
    {
        return $date === null ? null : substr((string) $date, 0, 10);
    }
}
