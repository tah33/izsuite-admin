<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionLine;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\CustomerUsageMetric;
use App\Models\User\CustomerUsageRecord;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerUsageMetricRepository;
use App\Repositories\User\CustomerUsageRecordRepository;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Support\Decimal;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * The billing periods a subscription's usage falls in, and what each one's
 * usage comes to (Doc 20 section 20.23 - Phase F1).
 *
 * - Usage counts for a day it was billed for (billedDays()): from its first
 *   billed day - its start, or its trial's end - to today, or its last day
 *   once it ended; never in its trial, nor (pausedOn()) while it was paused
 *   unless its billing continued.
 * - A day falls in the billing period its schedule has it in - the days
 *   before its anchor in its first, a day paused between two periods in the
 *   one after (CustomerSubscriptionSchedule::periodAt()).
 * - Each metered line or usage-based add-on bills its metric's approved
 *   usage of a period over what it includes, at its price, to the cent
 *   (CustomerPlanPricing). What waits for approval is shown apart.
 *
 * Phase F2: a period's usage is billed (CustomerUsageInvoicing) by its
 * metered lines as its own invoice had them (usage_lines) - its lines now,
 * for one not invoiced yet - each metric once: by the first line metering
 * it, over what they include together (billing()). Each period says whether
 * its usage is billed, and on which invoice.
 */
class CustomerUsagePeriods
{
    public function __construct(
        protected CustomerUsageRecordRepository $records,
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerUsageMetricRepository $metrics,
        protected CustomerSubscriptionSchedule $schedule,
        protected CustomerPlanPricing $pricing,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /**
     * Subscription $id's billing periods, the latest first - from the one
     * today falls in, or its last once it ended, back to its first - each
     * with its metered lines' usage, and the billing period whose invoice
     * billed it (billed) while that stands. None while it meters nothing.
     */
    public function of(Workspace $workspace, int $id, int $perPage, int $page): LengthAwarePaginator
    {
        $subscription = $this->subscriptions->findForUsage($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');
        $days         = $this->billedDays($subscription, $this->calendar->today($workspace)->toDateString());

        if ($this->meteredLines($subscription)->isEmpty() || $days === null) {
            return new LengthAwarePaginator([], 0, $perPage, $page);
        }

        $first   = $this->schedule->periodAt($subscription, $days['from'])[0];
        $last    = $this->schedule->periodAt($subscription, $days['until'])[0];
        $top     = $last - ($page - 1) * $perPage;
        $periods = $top < $first ? [] : array_map(fn (int $n) => $this->period($subscription, $n, $first, $last, $days), range($top, max($first, $top - $perPage + 1)));
        $sums    = $periods === [] ? [] : $this->bucket($this->records->countingOf($subscription, end($periods)['starts_on'], $periods[0]['ends_on']), $periods);
        $kept    = $this->periods->periodsOf($subscription, array_column($periods, 'sequence'));
        $ranges  = $this->periods->usageRangesOf($subscription);
        $lines   = array_map(fn (array $period) => $this->billing($this->linesFor($subscription, $kept->get($period['sequence']))), $periods);
        $metrics = $this->metrics->findManyFor($workspace, array_merge([], ...array_map(fn (array $own) => array_column($own, 'metric_id'), $lines)));
        $ended   = $subscription->hasEnded();

        return new LengthAwarePaginator(array_map(fn (array $period, int $at) => [
            ...$period,
            'current' => ! $ended && $period['sequence'] === $last,
            'billed'  => $this->billedBy($ranges, $period),
            'lines'   => array_map(fn (array $line) => $this->usageOf($line, $sums[$at][$line['metric_id']] ?? [], $metrics->get($line['metric_id'])), $lines[$at]),
        ], $periods, array_keys($periods)), $last - $first + 1, $perPage, $page);
    }

    /**
     * The days its usage counts for: from its first billed day to today, or
     * its last billed day once it ended. None in its trial, as a draft, or
     * once it ended without being billed.
     *
     * @return array{from: string, until: string}|null
     */
    public function billedDays(CustomerSubscription $subscription, string $today): ?array
    {
        if ($subscription->isDraft() || $subscription->isTrialing()) {
            return null;
        }

        $from  = ($subscription->trial_end_date ?? $subscription->start_date)->toDateString();
        $until = match ($subscription->status) {
            // Cancelled from its day - or to be, its last day kept to the one before; none: cancelled in its trial.
            CustomerSubscription::CANCELLED, CustomerSubscription::CANCELLATION_SCHEDULED => $subscription->cancels_on?->copy()->subDay()->toDateString(),
            // Phase E4b: its term over; none: its trial ended without it being made active.
            CustomerSubscription::EXPIRED => $subscription->activated_at ? ($this->schedule->term($subscription)['ends_on'] ?? null) : null,
            default                       => $today,
        };

        return $until === null || $until < $from ? null : ['from' => $from, 'until' => min($until, $today)];
    }

    /** The pause $day fell in that did not continue its billing - none: billed as any other day. */
    public function pausedOn(CustomerSubscription $subscription, string $day): ?CustomerSubscriptionPause
    {
        return $subscription->pauses->first(fn (CustomerSubscriptionPause $pause) => $pause->billing !== CustomerSubscriptionPause::CONTINUE
            && $pause->paused_on->toDateString() <= $day
            && ($pause->resumed_on === null || $day < $pause->resumed_on->toDateString()));
    }

    /** Its metered lines, then its usage-based add-ons, in their order. */
    public function meteredLines(CustomerSubscription $subscription): Collection
    {
        return $subscription->lines->concat($subscription->addons)
            ->filter(fn (CustomerSubscriptionLine $line) => $line->billing_model === CustomerPlan::METERED && $line->usage_metric_id !== null)
            ->values();
    }

    /**
     * Phase F2: its metered lines and usage-based add-ons as they are now -
     * as a billing period invoiced now keeps them (usage_lines). None: it
     * meters nothing.
     *
     * @return list<array{line_id: int, addon: bool, metric_id: int, item_id: ?int, description: ?string, included: string, unit_price: string}>|null
     */
    public function linesNow(CustomerSubscription $subscription): ?array
    {
        $lines = $this->meteredLines($subscription);

        return $lines->isEmpty() ? null : $lines->map(fn (CustomerSubscriptionLine $line) => [
            'line_id'     => (int) $line->id,
            'addon'       => (bool) $line->is_addon,
            'metric_id'   => (int) $line->usage_metric_id,
            'item_id'     => $line->item_id === null ? null : (int) $line->item_id,
            'description' => $line->description,
            'included'    => bcadd((string) ($line->included_quantity ?? '0'), '0', 3),
            'unit_price'  => bcadd((string) $line->unit_price, '0', 2),
        ])->all();
    }

    /** Phase F2: the metered lines a period's usage is billed by - its own invoice's ($kept), else its lines now. */
    public function linesFor(CustomerSubscription $subscription, ?CustomerSubscriptionPeriod $kept): array
    {
        return $kept?->usage_lines ?? $this->linesNow($subscription) ?? [];
    }

    /**
     * Phase F2: $lines billing each metric once - by the first metering it,
     * over what they include together.
     */
    public function billing(array $lines): array
    {
        $billing = [];

        foreach ($lines as $line) {
            $metric = (int) $line['metric_id'];

            if (isset($billing[$metric])) {
                $billing[$metric]['included'] = bcadd($billing[$metric]['included'], $line['included'], 3);

                continue;
            }

            $billing[$metric] = $line;
        }

        return array_values($billing);
    }

    /**
     * $line's usage of a period, from $sums (its metric's quantities by
     * status): approved (used) and waiting for approval; what it includes,
     * the usage over it, and what that comes to at its price.
     */
    public function usageOf(array $line, array $sums, ?CustomerUsageMetric $metric = null): array
    {
        $used = $sums[CustomerUsageRecord::APPROVED] ?? '0.000';

        return [
            'line'       => $line,
            'metric'     => $metric,
            'used'       => $used,
            'waiting'    => $sums[CustomerUsageRecord::PENDING] ?? '0.000',
            'included'   => $line['included'],
            'over'       => Decimal::max('0.000', bcsub($used, $line['included'], 3)),
            'unit_price' => $line['unit_price'],
            'amount'     => $this->pricing->amount(CustomerPlan::METERED, $used, $line['unit_price'], [], $line['included']),
        ];
    }

    /**
     * Phase F2: the billing periods from $from to $until, the earliest first
     * - each its number and its days within them; none with no days left.
     *
     * @return list<array{sequence: int, starts_on: string, ends_on: string}>
     */
    public function periodsIn(CustomerSubscription $subscription, string $from, string $until): array
    {
        $periods = [];

        foreach (range($this->schedule->periodAt($subscription, $from)[0], $this->schedule->periodAt($subscription, $until)[0]) as $n) {
            [$start, $end] = $this->schedule->period($subscription, $n);
            $starts        = max($start->toDateString(), $from);
            $ends          = min($end->toDateString(), $until);

            if ($starts <= $ends) {
                $periods[] = ['sequence' => $n, 'starts_on' => $starts, 'ends_on' => $ends];
            }
        }

        return $periods;
    }

    /**
     * $records summed by period (their keys in $periods), metric and status,
     * to the third place: each day in the first period ending on or after it,
     * as periodAt() has it.
     *
     * @return array<int, array<int, array<string, string>>>
     */
    public function bucket(Collection $records, array $periods): array
    {
        $kept        = [];
        $oldestFirst = $periods;

        uasort($oldestFirst, fn (array $a, array $b) => strcmp($a['starts_on'], $b['starts_on']));

        foreach ($records as $record) {
            $day = $record->used_on->toDateString();
            $at  = array_key_first(array_filter($oldestFirst, fn (array $period) => $day <= $period['ends_on']));

            if ($at !== null) {
                $kept[$at][(int) $record->usage_metric_id][$record->status][] = (string) $record->quantity;
            }
        }

        return array_map(fn (array $metrics) => array_map(fn (array $statuses) => array_map(fn (array $quantities) => Decimal::sum($quantities, 3), $statuses), $metrics), $kept);
    }

    /** "12,500", "0.125": a quantity in words, its thousands marked, no more places than it has. */
    public static function quantityWords(string $quantity): string
    {
        [$whole, $places] = explode('.', bcadd($quantity, '0', 3));
        $places           = rtrim($places, '0');

        return number_format((float) $whole).($places === '' ? '' : ".{$places}");
    }

    /**
     * Period $n: its number and days, as usage counts them - the first from
     * its first billed day (its days before its anchor, or after its
     * trial), the last, once it ended, to its last billed day.
     */
    private function period(CustomerSubscription $subscription, int $n, int $first, int $last, array $days): array
    {
        [$start, $end] = $this->schedule->period($subscription, $n);

        return [
            'sequence'  => $n,
            'starts_on' => $n === $first ? $days['from'] : $start->toDateString(),
            'ends_on'   => $n === $last && $subscription->hasEnded() ? $days['until'] : $end->toDateString(),
        ];
    }

    /** Phase F2: the billing period whose invoice billed $period's usage - its days among those it took - while it stands. */
    private function billedBy(Collection $ranges, array $period): ?CustomerSubscriptionPeriod
    {
        $by = $ranges->first(fn (CustomerSubscriptionPeriod $row) => $row->usage_from->toDateString() <= $period['starts_on'] && $period['ends_on'] <= $row->usage_until->toDateString());

        return $by?->stands() ? $by : null;
    }
}
