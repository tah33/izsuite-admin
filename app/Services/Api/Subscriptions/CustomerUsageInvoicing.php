<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerUsageMetricRepository;
use App\Repositories\User\CustomerUsageRecordRepository;
use App\Repositories\User\ItemRepository;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Metered invoicing (Doc 20 section 20.23 - Phase F2): a billing period's
 * approved usage, billed once the period has ended, on the first of its
 * subscription's invoices made after it.
 *
 * - The days an invoice bills the usage of (usage_from, usage_until): those
 *   of its subscription's periods ended by its billing day - in advance the
 *   period before its own, in arrears its own - not billed before; fixed as
 *   it is first invoiced, kept as it is invoiced again. An ended
 *   subscription's last ones are billed on an invoice of their own
 *   (CustomerSubscriptionLastUsage).
 * - Each period's usage of each metric it meters, by its lines as its own
 *   invoice had them (CustomerUsagePeriods::billing()): what is included
 *   first, the rest at the line's price - as its Usage card shows it,
 *   without the subscription's discount - on a line of its own saying so
 *   (charge usage). None over what is included: no line.
 * - The approved usage of those days is claimed by it (billed_period_id):
 *   Invoiced while its invoice stands; approved again once that is voided
 *   or its draft deleted, and billed again as it is invoiced again.
 * - Once billed, those days take no more usage (billedOn()): none recorded
 *   for them, and none waiting approved.
 */
class CustomerUsageInvoicing
{
    public function __construct(
        protected CustomerUsagePeriods $usage,
        protected CustomerSubscriptionSchedule $schedule,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerUsageRecordRepository $records,
        protected CustomerUsageMetricRepository $metrics,
        protected ItemRepository $items,
    ) {}

    /**
     * The usage $period's invoice, made on $today, bills - its days fixed the
     * first time - each period's of each metric on a line of its own; its
     * days' approved usage claimed by it. None for a setup's, partial days',
     * change's or resumed days' own invoice.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(Workspace $workspace, CustomerSubscription $subscription, CustomerSubscriptionPeriod $period, string $today, Closure $taxFor): array
    {
        if (! $period->isPeriod() && ! $period->isUsage()) {
            return [];
        }

        if ($period->usage_until === null) {
            $days = $this->daysFor($subscription, $period, $today);

            if ($days === null) {
                return [];
            }

            $period = $this->periods->update($period, ['usage_from' => $days[0], 'usage_until' => $days[1]]);
        }

        $periods = $this->usage->periodsIn($subscription, $period->usage_from->toDateString(), $period->usage_until->toDateString());
        $sums    = $this->usage->bucket($this->records->claim($subscription, $period, $period->usage_from->toDateString(), $period->usage_until->toDateString()), $periods);
        $kept    = $this->periods->periodsOf($subscription, array_column($periods, 'sequence'));
        $lines   = array_map(fn (array $days) => $this->usage->billing($this->usage->linesFor($subscription, $kept->get($days['sequence']))), $periods);
        $all     = array_merge([], ...$lines);
        $metrics = $this->metrics->findManyFor($workspace, array_column($all, 'metric_id'));
        $items   = $this->items->findManyInWorkspace($workspace->id, array_filter(array_column($all, 'item_id')))->keyBy('id');
        $live    = $subscription->lines->concat($subscription->addons)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $rows    = [];

        foreach ($periods as $at => $days) {
            foreach ($lines[$at] as $line) {
                $usage = $this->usage->usageOf($line, $sums[$at][$line['metric_id']] ?? []);

                if (Decimal::isZero($usage['amount'])) {
                    continue;
                }

                $item   = $line['item_id'] === null ? null : $items->get($line['item_id']);
                $metric = $metrics->get($line['metric_id']);
                $rows[] = [
                    'item_id'      => $item?->id,
                    'name'         => $item?->name ?? $line['description'] ?? $subscription->number,
                    'description'  => implode("\n", array_filter([
                        $line['description'],
                        "{$metric?->name}: ".CustomerUsagePeriods::quantityWords($usage['used']).' used, '.CustomerUsagePeriods::quantityWords($usage['included']).' included',
                        "{$subscription->number}/".($days['sequence'] + 1).": {$this->day($workspace, $days['starts_on'])} to {$this->day($workspace, $days['ends_on'])}",
                    ])),
                    'quantity'     => $usage['over'],
                    'unit'         => $metric ? mb_substr($metric->unit, 0, 20) : null,
                    'unit_price'   => $usage['unit_price'],
                    'tax_rate_id'  => $item ? $taxFor($item) : null,
                    // Its line, while it has it - one a change took away is no longer there to name.
                    'customer_subscription_line_id' => in_array($line['line_id'], $live, true) ? $line['line_id'] : null,
                    'customer_subscription_charge'  => 'usage',
                ];
            }
        }

        return $rows;
    }

    /**
     * The days of an ended $subscription's usage still to bill on $today: from
     * the day after the last billed - or its first billed day - to its last
     * billed day, once that has passed. None: none left, or it has not ended.
     *
     * @return array{0: string, 1: string}|null
     */
    public function lastDays(CustomerSubscription $subscription, string $today): ?array
    {
        $days = $subscription->hasEnded() ? $this->usage->billedDays($subscription, $today) : null;

        if ($days === null || $days['until'] >= $today) {
            return null;
        }

        $from = $this->fromOf($subscription, $days);

        return $from > $days['until'] ? null : [$from, $days['until']];
    }

    /**
     * The billing period whose invoice billed $subscription's usage of $day,
     * while that stands - nothing to bill, or its invoice there and not void.
     * None: that day's usage is not billed.
     */
    public function billedOn(CustomerSubscription $subscription, string $day): ?CustomerSubscriptionPeriod
    {
        $by = $this->periods->usageRangeOn($subscription, $day);

        return $by?->stands() ? $by : null;
    }

    /** "on invoice INV-00012", "on a draft invoice", "with nothing over what it includes": how $by billed its days' usage. */
    public function billedWords(CustomerSubscriptionPeriod $by): string
    {
        return match (true) {
            $by->status === CustomerSubscriptionPeriod::NOTHING => 'with nothing over what it includes',
            $by->invoice->isDraft()                              => 'on a draft invoice',
            default                                             => "on invoice {$by->invoice->number}",
        };
    }

    /**
     * The days $period's invoice bills the usage of, made on $today: from the
     * day after the last billed - or its first billed day - to the last day
     * of its periods ended by its billing day; for its last usage (kind
     * usage), its last billed day. None: no such days, or it meters nothing
     * and has no usage.
     *
     * @return array{0: string, 1: string}|null
     */
    private function daysFor(CustomerSubscription $subscription, CustomerSubscriptionPeriod $period, string $today): ?array
    {
        $days = $this->usage->billedDays($subscription, $today);

        if ($days === null || ($this->usage->meteredLines($subscription)->isEmpty() && ! $this->records->anyOf($subscription))) {
            return null;
        }

        $from  = $this->fromOf($subscription, $days);
        $until = $period->isUsage() ? $days['until'] : $this->endedBy($subscription, min($period->bill_on->toDateString(), $today), $days);

        return $until < $from ? null : [$from, $until];
    }

    /** The first day of its usage not billed: the day after the last billed, or its first billed day. */
    private function fromOf(CustomerSubscription $subscription, array $days): string
    {
        $last = $this->periods->usageUntilOf($subscription);

        return $last === null ? $days['from'] : CarbonImmutable::parse($last)->addDay()->toDateString();
    }

    /**
     * The last day of $subscription's periods ended by $day: the day before
     * the one $day falls in begins - its first from its first billed day -
     * or its last billed day, once that is before $day.
     */
    private function endedBy(CustomerSubscription $subscription, string $day, array $days): string
    {
        if ($days['until'] < $day) {
            return $days['until'];
        }

        [$n, $start] = $this->schedule->periodAt($subscription, $day);
        $begins      = $n === $this->schedule->periodAt($subscription, $days['from'])[0] ? $days['from'] : $start->toDateString();

        return CarbonImmutable::parse($begins)->subDay()->toDateString();
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
