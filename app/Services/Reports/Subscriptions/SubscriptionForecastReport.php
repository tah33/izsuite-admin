<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Repositories\User\ExpenseReportRepository;
use App\Repositories\User\PurchaseReportRepository;
use App\Repositories\User\SalesReportRepository;
use App\Repositories\User\SubscriptionReportRepository;
use App\Services\Api\BusinessSetup\ExchangeRateService;
use App\Services\Api\Subscriptions\CustomerSubscriptionMrr;
use App\Services\Api\Subscriptions\CustomerSubscriptionPeriods;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\ReportTable;
use App\Services\Reports\SalesFigures;
use App\Services\Shared\BusinessCalendar;
use App\Support\Decimal;

/**
 * Billing Forecast (Doc 20 section 20.35 - Phase J1): what the subscriptions
 * billed now are still to invoice, from today - or the range's first day,
 * if later - to the range's last: each billing period whose day falls in it,
 * as the schedule steps them (CustomerSubscriptionPeriods), none on or after
 * a cancellation, after a term not renewed, or in a pause that stops billing
 * or waits for its resumption. Each at its recurring charges now, after its
 * discount and before tax, in the base currency at today's rate. By month
 * unless by week, plan or customer.
 */
class SubscriptionForecastReport extends SubscriptionReport
{
    /** Its groupings: the first unless asked. */
    public const GROUPS = ['month' => 'Month', 'week' => 'Week', 'plan' => 'Plan', 'customer' => 'Customer'];

    /** The most billing periods a subscription is stepped through - a daily one's year and more. */
    private const MOST = 400;

    public function __construct(
        SalesReportRepository $sales,
        SalesFigures $figures,
        ReportPeriod $period,
        PurchaseReportRepository $purchases,
        ExpenseReportRepository $expenses,
        SubscriptionReportRepository $reports,
        CustomerSubscriptionMrr $mrr,
        BusinessCalendar $calendar,
        CustomerSubscriptionSettingRepository $settings,
        protected CustomerSubscriptionPeriods $periods,
        protected ExchangeRateService $rates,
    ) {
        parent::__construct($sales, $figures, $period, $purchases, $expenses, $reports, $mrr, $calendar, $settings);
    }

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by      = array_key_exists($filters['group_by'], self::GROUPS) ? $filters['group_by'] : 'month';
        $today   = $this->calendar->today($workspace)->toDateString();
        $window  = [...$filters, 'from' => max($filters['from'], $today)];
        $blank   = ['invoices' => 0, 'subscriptions' => [], 'amount' => '0.00'];
        $rows    = $window['from'] <= $window['to'] ? $this->periodRows($window, $by, $blank) : [];
        $base    = $workspace->base_currency;
        $rates   = [];
        $billed  = [];
        $unrated = 0;

        foreach ($window['from'] <= $window['to'] ? $this->reports->forecastable($workspace, $filters) : [] as $subscription) {
            $rate = $rates[$subscription->currency] ??= $this->rates->rateOn($workspace, $subscription->currency, $today) ?? '';

            if ($rate === '') {
                $unrated++;

                continue;
            }

            $amount = Decimal::round(bcmul(Decimal::of($subscription->amount), $rate, 8));

            foreach ($this->billDays($subscription, $window['from'], $window['to']) as $day) {
                [$key, $label, $order, $link] = $this->forecastGroup($filters, $by, $subscription, $day);
                $rows[$key] ??= ['group' => $label, 'order' => $order, ...$blank, 'link' => $link];
                $rows[$key]['invoices']++;
                $rows[$key]['subscriptions'][$subscription->id] = true;
                $rows[$key]['amount']                           = $this->add($rows[$key]['amount'], $amount);
                $billed[$subscription->id]                      = true;
            }
        }

        $rows   = $this->sorted(array_map(fn (array $row) => [...$row, 'subscriptions' => count($row['subscriptions'])], $rows), $by, 'amount');
        $total  = Decimal::sum(array_column($rows, 'amount'));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Billing Forecast',
            period: ($window['from'] <= $window['to'] ? $this->between($window) : $this->between($filters)).$this->onPlan($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('invoices', 'Periods to Bill', 'number'),
                $this->column('subscriptions', 'Subscriptions', 'number'),
                $this->column('amount', 'Amount', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : ['group' => 'Total', 'invoices' => array_sum(array_column($rows, 'invoices')), 'subscriptions' => count($billed), 'amount' => $total],
            summary: [['label' => 'To Be Invoiced', 'value' => $total, 'currency' => $base]],
            notes: array_values(array_filter([
                $window['from'] > $window['to'] ? 'The range is over: choose one that ends today or later, to see what is still to be invoiced.' : null,
                'From today - or the range\'s first day, if later - each billing period whose day falls in the range, as the schedule bills it: none on or after a cancellation, after a term not renewed, or in a pause that stops billing or waits for its resumption.',
                "An estimate at today's terms: each period at its subscription's recurring charges after its discount and before tax, in the base currency at today's rate - metered usage, one-time charges, part periods, changes scheduled and taxes aside. Subscriptions in a trial are left out until they become active.",
                $unrated > 0 ? "{$unrated} in a currency without a rate today ".($unrated === 1 ? 'is' : 'are').' not counted.' : null,
            ])),
            chart: in_array($by, self::PERIODS, true) ? ['label' => 'group', 'value' => 'amount'] : null,
        );
    }

    /** The days $subscription's billing periods are billed from $from to $to, as its schedule steps them. @return list<string> */
    private function billDays(CustomerSubscription $subscription, string $from, string $to): array
    {
        $at   = $this->periods->next($subscription);
        $at   = $at['kind'] === CustomerSubscriptionPeriod::PERIOD ? $at : $this->periods->at($subscription, 0);
        $days = [];

        for ($step = 0; $step < self::MOST && $at['bill_on'] <= $to; $step++) {
            if ($this->periods->cancelledBy($subscription, $at) || $this->periods->endedBy($subscription, $at)) {
                break;
            }

            if ($at['bill_on'] >= $from && ! $this->periods->pausedFor($subscription, $at) && ! $this->periods->heldFor($subscription, $at)) {
                $days[] = $at['bill_on'];
            }

            $at = $this->periods->at($subscription, $at['sequence'] + 1);
        }

        return $days;
    }

    /** @return array{0: string, 1: string, 2: string, 3: ?string} where a period billed on $day falls grouped $by */
    private function forecastGroup(array $filters, string $by, CustomerSubscription $subscription, string $day): array
    {
        if (in_array($by, self::PERIODS, true)) {
            $key = $this->period->bucket($day, $by, $filters['week_start'] ?? null);

            return [$key, $this->period->label($key, $by, $filters['date_format'] ?? null), $key, null];
        }

        return $by === 'plan'
            ? ['plan:'.($subscription->customer_plan_id ?? 0), $this->planName($subscription->plan?->name, $subscription->plan?->code), '', $subscription->plan ? "/subscriptions/plans/{$subscription->customer_plan_id}" : null]
            : ['customer:'.($subscription->contact_id ?? 0), $subscription->contact?->name ?? 'Removed', '', $subscription->contact ? "/contacts/{$subscription->contact_id}" : null];
    }
}
