<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionLine;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerUsageRecord;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionRepository;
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
 *   (CustomerPlanPricing) - after the period (Phase F2). What waits for
 *   approval is shown apart.
 */
class CustomerUsagePeriods
{
    public function __construct(
        protected CustomerUsageRecordRepository $records,
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionSchedule $schedule,
        protected CustomerPlanPricing $pricing,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /**
     * Subscription $id's billing periods, the latest first - from the one
     * today falls in, or its last once it ended, back to its first - each
     * with its metered lines' usage. None while it meters nothing.
     */
    public function of(Workspace $workspace, int $id, int $perPage, int $page): LengthAwarePaginator
    {
        $subscription = $this->subscriptions->findForUsage($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');
        $lines        = $this->meteredLines($subscription);
        $days         = $this->billedDays($subscription, $this->calendar->today($workspace)->toDateString());

        if ($lines->isEmpty() || $days === null) {
            return new LengthAwarePaginator([], 0, $perPage, $page);
        }

        $first   = $this->schedule->periodAt($subscription, $days['from'])[0];
        $last    = $this->schedule->periodAt($subscription, $days['until'])[0];
        $top     = $last - ($page - 1) * $perPage;
        $periods = $top < $first ? [] : array_map(fn (int $n) => $this->period($subscription, $n, $first, $last, $days), range($top, max($first, $top - $perPage + 1)));
        $sums    = $periods === [] ? [] : $this->sums($subscription, $periods);
        $ended   = $subscription->hasEnded();

        return new LengthAwarePaginator(array_map(fn (array $period, int $at) => [
            ...$period,
            'current' => ! $ended && $period['sequence'] === $last,
            'lines'   => $lines->map(fn (CustomerSubscriptionLine $line) => $this->usageOf($line, $sums[$at][(int) $line->usage_metric_id] ?? []))->values()->all(),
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
     * $line's usage of a period, from $sums (its metric's quantities by
     * status): approved (used) and waiting for approval; what it includes,
     * the usage over it, and what that comes to at its price.
     */
    public function usageOf(CustomerSubscriptionLine $line, array $sums): array
    {
        $used     = $sums[CustomerUsageRecord::APPROVED] ?? '0.000';
        $included = (string) ($line->included_quantity ?? '0.000');

        return [
            'line'       => $line,
            'used'       => $used,
            'waiting'    => $sums[CustomerUsageRecord::PENDING] ?? '0.000',
            'included'   => $included,
            'over'       => Decimal::max('0.000', bcsub($used, $included, 3)),
            'unit_price' => (string) $line->unit_price,
            'amount'     => $this->pricing->amount(CustomerPlan::METERED, $used, (string) $line->unit_price, [], $included),
        ];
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

    /**
     * Its usage that counts in $periods - the latest first - summed by
     * period (their keys), metric and status, to the third place: each day
     * in the first period ending on or after it, as periodAt() has it.
     *
     * @return array<int, array<int, array<string, string>>>
     */
    private function sums(CustomerSubscription $subscription, array $periods): array
    {
        $kept        = [];
        $oldestFirst = array_reverse($periods, true);

        foreach ($this->records->countingOf($subscription, end($periods)['starts_on'], $periods[0]['ends_on']) as $record) {
            $day = $record->used_on->toDateString();
            $at  = array_key_first(array_filter($oldestFirst, fn (array $period) => $day <= $period['ends_on']));

            $kept[$at][(int) $record->usage_metric_id][$record->status][] = (string) $record->quantity;
        }

        return array_map(fn (array $metrics) => array_map(fn (array $statuses) => array_map(fn (array $quantities) => Decimal::sum($quantities, 3), $statuses), $metrics), $kept);
    }
}
