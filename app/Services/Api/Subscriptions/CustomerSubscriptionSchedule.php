<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPause;
use Carbon\CarbonImmutable;

/**
 * A subscription's billing schedule (Doc 20 section 20.12 - Phase B1), in
 * whole days - the business's own, so neither UTC nor a change of clocks
 * moves them.
 *
 * Its billing periods follow one another from its billing anchor, each one
 * interval long: period n starts n intervals after the anchor, and ends the
 * day before the next starts. Each start is worked out from the anchor
 * itself, so an anchor on the 29th, 30th or 31st falls on the last day of a
 * shorter month and comes back to its own day after it (31 Jan, 28 Feb,
 * 31 Mar). The days from its start to its anchor are no period of its own.
 *
 * In advance, a period is invoiced on its first day; in arrears, once it is
 * over - on the first day of the next.
 *
 * Phase E2b: a pause that extended a subscription's term re-anchors its
 * billing as it resumes (its anchors): the period it was paused in ends
 * later, by the days paused, and from the day after, its periods follow one
 * another from that day. A subscription's own periods come from period() and
 * periodAt(), which read them; the rest of this class is the plain schedule
 * of one anchor.
 */
class CustomerSubscriptionSchedule
{
    /** At most this many steps to the period a day falls in, from the guess: a daily plan's period extended by a year's pause. */
    private const MOST_STEPS = 800;

    /**
     * Phase E2b: period $n (from 0) of $subscription - its first day, its
     * last, and its own days: a period its term was extended in does not
     * count its days paused. From its anchor - or the latest re-anchoring
     * that reaches it - unless it is the period a pause extended.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: int}
     */
    public function period(CustomerSubscription $subscription, int $n): array
    {
        $anchors  = $subscription->anchors;
        $extended = $anchors->last(fn (CustomerSubscriptionPause $pause) => $pause->extended_sequence === $n);

        if ($extended !== null) {
            return [$extended->extended_from->toImmutable()->startOfDay(), $extended->anchor_on->toImmutable()->startOfDay()->subDay(), (int) $extended->extended_days];
        }

        [$anchor, $first] = $this->anchorOf($subscription, fn (CustomerSubscriptionPause $pause) => $pause->anchor_sequence <= $n);
        $start            = $this->periodStart($anchor, $subscription->interval_count, $subscription->interval_unit, $n - $first);
        $end              = $this->periodStart($anchor, $subscription->interval_count, $subscription->interval_unit, $n - $first + 1)->subDay();

        return [$start, $end, (int) $start->diffInDays($end) + 1];
    }

    /**
     * Phase E2b: the period of $subscription $day falls in - [n, its first
     * day, its last, its own days] - the first while $day is before its
     * anchor; a day it was paused with no period under way: the one after.
     *
     * @return array{0: int, 1: CarbonImmutable, 2: CarbonImmutable, 3: int}
     */
    public function periodAt(CustomerSubscription $subscription, string $day): array
    {
        // A guess from the latest re-anchoring on or before $day - or its anchor - then put right.
        [$anchor, $first] = $this->anchorOf($subscription, fn (CustomerSubscriptionPause $pause) => $pause->anchor_on->toDateString() <= $day);
        $n                = $first + $this->periodOn($anchor, $subscription->interval_count, $subscription->interval_unit, $day)[0];
        [$start, $end, $days] = $this->period($subscription, $n);

        for ($steps = 0; $n > 0 && $start->toDateString() > $day && $steps < self::MOST_STEPS; $steps++) {
            [$start, $end, $days] = $this->period($subscription, --$n);
        }

        for ($steps = 0; $end->toDateString() < $day && $steps < self::MOST_STEPS; $steps++) {
            [$start, $end, $days] = $this->period($subscription, ++$n);
        }

        return [$n, $start, $end, $days];
    }

    /** Phase E2b: its latest re-anchoring that $reaches - [its day, the period beginning on it] - or its anchor, period 0. */
    private function anchorOf(CustomerSubscription $subscription, callable $reaches): array
    {
        $from = $subscription->anchors->last($reaches);

        return $from ? [$from->anchor_on->toDateString(), $from->anchor_sequence] : [$subscription->anchor_date->toDateString(), 0];
    }

    /** The first day of period $n (from 0) of a schedule anchored on $anchor, every $count $unit. */
    public function periodStart(string $anchor, int $count, string $unit, int $n): CarbonImmutable
    {
        $from  = CarbonImmutable::parse($anchor)->startOfDay();
        $steps = $count * $n;

        return match ($unit) {
            CustomerPlan::UNIT_DAY   => $from->addDays($steps),
            CustomerPlan::UNIT_WEEK  => $from->addWeeks($steps),
            CustomerPlan::UNIT_MONTH => $from->addMonthsNoOverflow($steps),
            default                  => $from->addYearsNoOverflow($steps),
        };
    }

    /**
     * The period $day falls in: [n, its first day, its last day] - the first
     * period while $day is before the anchor.
     *
     * @return array{0: int, 1: CarbonImmutable, 2: CarbonImmutable}
     */
    public function periodOn(string $anchor, int $count, string $unit, string $day): array
    {
        $on = CarbonImmutable::parse($day)->startOfDay();
        $n  = 0;

        if ($on->greaterThan(CarbonImmutable::parse($anchor))) {
            // A guess from whole intervals gone by, then put right: a month's or year's length varies.
            $n = max(0, intdiv($this->unitsBetween($anchor, $unit, $on), $count) - 1);

            while ($this->periodStart($anchor, $count, $unit, $n + 1)->lessThanOrEqualTo($on)) {
                $n++;
            }
        }

        return [$n, $this->periodStart($anchor, $count, $unit, $n), $this->periodStart($anchor, $count, $unit, $n + 1)->subDay()];
    }

    /** The day period $n is invoiced: its first day in advance, the day after its last in arrears. */
    public function invoiceDate(string $anchor, int $count, string $unit, string $timing, int $n): CarbonImmutable
    {
        return $this->periodStart($anchor, $count, $unit, $timing === CustomerPlan::IN_ARREARS ? $n + 1 : $n);
    }

    /** Whole days, weeks, months or years from $anchor to $on. */
    private function unitsBetween(string $anchor, string $unit, CarbonImmutable $on): int
    {
        $from = CarbonImmutable::parse($anchor)->startOfDay();

        return (int) match ($unit) {
            CustomerPlan::UNIT_DAY   => $from->diffInDays($on),
            CustomerPlan::UNIT_WEEK  => $from->diffInWeeks($on),
            CustomerPlan::UNIT_MONTH => $from->diffInMonths($on),
            default                  => $from->diffInYears($on),
        };
    }
}
