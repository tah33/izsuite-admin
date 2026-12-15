<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\Workspace;
use App\Services\Api\BusinessSetup\ExchangeRateService;
use App\Services\Shared\BusinessCalendar;
use App\Support\Decimal;

/**
 * Monthly recurring revenue (Doc 20 section 20.4 - Phase I1): what a
 * subscription's recurring charges - its amount each period, after its
 * discount and before tax, metered usage and one-time charges aside - come
 * to in a month. A monthly one's as they are, one every 3 months' a third, a
 * yearly one's a twelfth, a weekly one's 52 weeks over 12 months, a daily
 * one's 365 days over 12. In the base currency at the rate in force today,
 * as CRM's forecast values opportunities: an estimate, never a sale. One of
 * a currency without a rate today has none, and is counted apart.
 */
class CustomerSubscriptionMrr
{
    /** How many of each interval unit come to a year. */
    private const IN_A_YEAR = [CustomerPlan::UNIT_DAY => '365', CustomerPlan::UNIT_WEEK => '52', CustomerPlan::UNIT_MONTH => '12', CustomerPlan::UNIT_YEAR => '1'];

    public function __construct(
        protected ExchangeRateService $rates,
        protected BusinessCalendar $calendar,
    ) {}

    /** What $amount every $count $unit (a CustomerPlan unit) comes to in a month, in its own currency. */
    public function monthly(string $amount, string $unit, int $count): string
    {
        return bcdiv(bcmul($amount, self::IN_A_YEAR[$unit], 6), (string) (12 * max(1, $count)), 6);
    }

    /**
     * Each of $subscriptions' MRR in the base currency at today's rates, to
     * the cent - null where its currency has no rate today - by id, each
     * currency's rate read once. Each row has its id, currency, amount,
     * interval_unit and interval_count.
     *
     * @return array<int, string|null>
     */
    public function of(Workspace $workspace, iterable $subscriptions): array
    {
        $today  = $this->calendar->today($workspace)->toDateString();
        $rates  = [];
        $values = [];

        foreach ($subscriptions as $row) {
            $rate = $rates[$row->currency] ??= $this->rates->rateOn($workspace, $row->currency, $today) ?? '';

            $values[(int) $row->id] = $rate === ''
                ? null
                : Decimal::round(bcmul($this->monthly(Decimal::of($row->amount), $row->interval_unit, (int) $row->interval_count), $rate, 8));
        }

        return $values;
    }

    /**
     * What $values (of()'s) come to together, those without a rate left out
     * and counted.
     *
     * @param  array<int, string|null>  $values
     * @return array{total: string, unrated: int}
     */
    public function total(array $values): array
    {
        $rated = array_filter($values, fn (?string $value) => $value !== null);

        return ['total' => Decimal::sum($rated), 'unrated' => count($values) - count($rated)];
    }
}
