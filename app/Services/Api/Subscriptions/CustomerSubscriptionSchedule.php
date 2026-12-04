<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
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
 */
class CustomerSubscriptionSchedule
{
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
