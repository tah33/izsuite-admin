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
 *
 * Phase E3b: so does a plan change to a plan billed at another interval or
 * timing (its planAnchors): the period it takes effect in ends the day before
 * - cut short - and from that day its periods follow one another at the new
 * plan's interval, billed at its timing. Each stretch of its schedule keeps
 * its own interval and timing (stretches()): a pause's, those it then had.
 */
class CustomerSubscriptionSchedule
{
    /** At most this many steps to the period a day falls in, from the guess: a daily plan's period extended by a year's pause. */
    private const MOST_STEPS = 800;

    /**
     * Phase E2b: period $n (from 0) of $subscription - its first day, its
     * last, and its own days: a period its term was extended in does not
     * count its days paused. From its anchor - or the latest re-anchoring
     * that reaches it - unless it is the period a pause extended. Phase E3b:
     * at its stretch's interval; one whose next period begins its billing
     * again ends the day before - none of its days left, when that is the day
     * it began on.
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

        $stretches = $this->stretches($subscription);
        $from      = $this->stretchOf($stretches, fn (array $stretch) => $stretch['first'] <= $n);
        $start     = $this->periodStart($from['on'], $from['count'], $from['unit'], $n - $from['first']);
        $end       = $this->periodStart($from['on'], $from['count'], $from['unit'], $n - $from['first'] + 1)->subDay();
        $next      = collect($stretches)->first(fn (array $stretch) => $stretch['first'] === $n + 1);

        if ($next !== null && $next['on'] <= $end->toDateString()) {
            $end = CarbonImmutable::parse($next['on'])->startOfDay()->subDay();
        }

        return [$start, $end, $end->lessThan($start) ? 0 : (int) $start->diffInDays($end) + 1];
    }

    /**
     * Phase E4b: $subscription's current term - from period term_sequence,
     * term_periods of them - its first and last days, and the day the next
     * would begin. None: it has no term.
     *
     * @return array{starts_on: string, ends_on: string, renews_on: string}|null
     */
    public function term(CustomerSubscription $subscription): ?array
    {
        if (! $subscription->hasTerm()) {
            return null;
        }

        $next = $subscription->term_sequence + $subscription->term_periods;

        return [
            'starts_on' => $this->period($subscription, $subscription->term_sequence)[0]->toDateString(),
            'ends_on'   => $this->period($subscription, $next - 1)[1]->toDateString(),
            'renews_on' => $this->period($subscription, $next)[0]->toDateString(),
        ];
    }

    /** Phase E3b: whether period $n of $subscription is billed in advance or in arrears - as its stretch is. */
    public function timingOf(CustomerSubscription $subscription, int $n): string
    {
        return $this->stretchOf($this->stretches($subscription), fn (array $stretch) => $stretch['first'] <= $n)['timing'];
    }

    /** Phase E3b: the day its periods are worked out from now - its latest re-anchoring's (E2b, E3b), or its anchor. */
    public function anchorOn(CustomerSubscription $subscription): string
    {
        $stretches = $this->stretches($subscription);

        return end($stretches)['on'];
    }

    /**
     * Phase E3b: the stretches of $subscription's schedule, in order - from
     * its anchor, period 0, at the interval and timing it was activated with
     * (those its first plan change billed otherwise found); then from each
     * re-anchoring, the period beginning on it: a pause's that extended its
     * term (E2b), at the interval and timing it then had; a plan change's
     * billed otherwise, at the new plan's.
     *
     * @return list<array{on: string, first: int, count: int, unit: string, timing: string}>
     */
    public function stretches(CustomerSubscription $subscription): array
    {
        $changes = $subscription->planAnchors;
        $base    = $changes->first();
        $rows    = [[
            'on'     => $subscription->anchor_date->toDateString(),
            'first'  => 0,
            'order'  => [0, 0],
            'count'  => (int) ($base?->from_interval_count ?? $subscription->interval_count),
            'unit'   => $base?->from_interval_unit ?? $subscription->interval_unit,
            'timing' => $base?->from_timing ?? $subscription->timing,
        ]];

        foreach ($subscription->anchors as $pause) {
            $rows[] = ['on' => $pause->anchor_on->toDateString(), 'first' => (int) $pause->anchor_sequence, 'order' => [1, (int) $pause->id], 'count' => null, 'unit' => null, 'timing' => null];
        }

        foreach ($changes as $change) {
            $rows[] = ['on' => $change->anchor_on->toDateString(), 'first' => (int) $change->anchor_sequence, 'order' => [2, (int) $change->id], 'count' => (int) $change->to_interval_count, 'unit' => $change->to_interval_unit, 'timing' => $change->to_timing];
        }

        usort($rows, fn (array $a, array $b) => [$a['first'], $a['on'], ...$a['order']] <=> [$b['first'], $b['on'], ...$b['order']]);

        foreach ($rows as $at => $row) {
            // A pause's keeps the interval and timing it had.
            $rows[$at] = $row['count'] === null ? [...$row, 'count' => $rows[$at - 1]['count'], 'unit' => $rows[$at - 1]['unit'], 'timing' => $rows[$at - 1]['timing']] : $row;
            unset($rows[$at]['order']);
        }

        return $rows;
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
        $from                 = $this->stretchOf($this->stretches($subscription), fn (array $stretch) => $stretch['on'] <= $day);
        $n                    = $from['first'] + $this->periodOn($from['on'], $from['count'], $from['unit'], $day)[0];
        [$start, $end, $days] = $this->period($subscription, $n);

        for ($steps = 0; $n > 0 && $start->toDateString() > $day && $steps < self::MOST_STEPS; $steps++) {
            [$start, $end, $days] = $this->period($subscription, --$n);
        }

        for ($steps = 0; $end->toDateString() < $day && $steps < self::MOST_STEPS; $steps++) {
            [$start, $end, $days] = $this->period($subscription, ++$n);
        }

        return [$n, $start, $end, $days];
    }

    /** Phase E2b: its latest stretch that $reaches - from a re-anchoring - or its first, from its anchor. Phase E3b: of stretches(). */
    private function stretchOf(array $stretches, callable $reaches): array
    {
        return collect($stretches)->last($reaches) ?? $stretches[0];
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
