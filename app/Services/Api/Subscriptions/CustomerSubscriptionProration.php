<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionLine;
use App\Support\Decimal;
use Carbon\CarbonImmutable;

/**
 * Proration (Doc 20 section 20.17 - Phase D2a) of a subscription that starts
 * partway through a billing period. Its partial days run from its start, or
 * its trial's end, to the day before its anchor. They are a share of the
 * period they fall in: the one before its anchor, as its schedule reckons
 * it. How they are billed follows its proration policy:
 *
 * - none, or next renewal: not billed, its billing starting on its anchor;
 * - immediate: invoiced on their own, on their first day, by the schedule,
 *   before its first period (a row of kind partial, "SUB-00001/Partial");
 * - next invoice: added to its first period's invoice.
 *
 * What is prorated: its recurring lines and add-ons, by days. What they come
 * to each period is multiplied by the days over the period's days, rounded to
 * the cent, and shared over them by what each comes to. Metered usage
 * (Phase F) and one-time charges (charged in full, once) are left out.
 *
 * Its discount comes off as it does each period: its percentage, or its
 * amount prorated alike. Each prorated line is an invoice line of its own,
 * saying its days, and taxed as any other.
 */
class CustomerSubscriptionProration
{
    /** Prorated by days: what is billed each period by its price, not by its usage, nor once. */
    private const NOT_PRORATED = [CustomerPlan::METERED, CustomerPlan::ONE_TIME];

    public function __construct(protected CustomerSubscriptionSchedule $schedule) {}

    /**
     * Its partial days, from its start or its trial's end to the day before
     * its anchor, and the days of the period they fall in. None when its
     * anchor is that first day.
     *
     * @return array{starts_on: string, ends_on: string, days: int, of_days: int}|null
     */
    public function partial(CustomerSubscription $subscription): ?array
    {
        $from   = ($subscription->trial_end_date ?? $subscription->start_date)->toDateString();
        $anchor = $subscription->anchor_date->toDateString();

        if ($anchor <= $from) {
            return null;
        }

        $end    = CarbonImmutable::parse($anchor);
        $before = $this->schedule->periodStart($anchor, $subscription->interval_count, $subscription->interval_unit, -1);
        $days   = (int) CarbonImmutable::parse($from)->diffInDays($end);

        return [
            'starts_on' => $from,
            'ends_on'   => $end->subDay()->toDateString(),
            'days'      => $days,
            'of_days'   => max($days, (int) $before->diffInDays($end)),
        ];
    }

    /** Whether its partial days are billed on an invoice of their own. */
    public function billsAlone(CustomerSubscription $subscription): bool
    {
        return $subscription->proration === CustomerPlan::PRORATE_IMMEDIATE && $this->partial($subscription) !== null;
    }

    /** Whether its partial days are billed on its first period's invoice. */
    public function billsWithFirst(CustomerSubscription $subscription): bool
    {
        return $subscription->proration === CustomerPlan::PRORATE_NEXT_INVOICE && $this->partial($subscription) !== null;
    }

    /** The day its first invoice is due: its partial days' first, where they are billed alone - else its first period's billing day. */
    public function firstBillOn(CustomerSubscription $subscription): string
    {
        return $this->billsAlone($subscription) ? $this->partial($subscription)['starts_on'] : $this->firstPeriodBillOn($subscription);
    }

    /**
     * Its first period's billing day: its first day, or billed in arrears the
     * day after its last - (Phase E2b) later, where a pause that extended its
     * term ran that period on.
     */
    private function firstPeriodBillOn(CustomerSubscription $subscription): string
    {
        [$start, $end] = $this->schedule->period($subscription, 0);

        return ($subscription->timing === CustomerPlan::IN_ARREARS ? $end->addDay() : $start)->toDateString();
    }

    /**
     * What each of its recurring lines and add-ons comes to for $partial's
     * days, by its id: what they come to each period, times the days over
     * the period's, to the cent - shared over them by what each comes to.
     *
     * @param  array{days: int, of_days: int}  $partial
     * @return array<int, string>
     */
    public function amounts(CustomerSubscription $subscription, array $partial): array
    {
        $lines = $subscription->lines->concat($subscription->addons)
            ->filter(fn (CustomerSubscriptionLine $line) => ! in_array($line->billing_model, self::NOT_PRORATED, true))
            ->values();

        if ($lines->isEmpty()) {
            return [];
        }

        $each  = $lines->map(fn (CustomerSubscriptionLine $line) => (string) $line->amount)->all();
        $total = $this->share(Decimal::sum($each), $partial);

        return array_combine($lines->map(fn (CustomerSubscriptionLine $line) => $line->id)->all(), Decimal::shares($total, $each));
    }

    /**
     * What its discount takes off $base, what the lines that take one come
     * to. Its percentage of it, or its amount - for $partial's days, prorated
     * alike - never more than $base.
     */
    public function off(CustomerSubscription $subscription, string $base, ?array $partial = null): string
    {
        if (! $subscription->discount_type || Decimal::isZero($base)) {
            return '0.00';
        }

        if ($subscription->discount_type === CustomerSubscription::PERCENT) {
            return Decimal::round(bcdiv(bcmul($base, (string) $subscription->discount_value, 6), '100', 6));
        }

        $amount = Decimal::round((string) $subscription->discount_value);

        return Decimal::min($partial ? $this->share($amount, $partial) : $amount, $base);
    }

    /**
     * Its partial days as its page shows them (20.17: the customer sees the
     * effective date and the adjustment): their days, how they are billed,
     * when, and what they come to before tax, after its discount. None when
     * they are not billed.
     *
     * @return array{starts_on: string, ends_on: string, days: int, of_days: int, bill_on: string, amount: string}|null
     */
    public function shown(CustomerSubscription $subscription): ?array
    {
        $partial = $this->partial($subscription);

        if ($partial === null || ! in_array($subscription->proration, [CustomerPlan::PRORATE_IMMEDIATE, CustomerPlan::PRORATE_NEXT_INVOICE], true)) {
            return null;
        }

        $amounts = $this->amounts($subscription, $partial);
        $taking  = $subscription->lines->concat($subscription->addons)
            ->filter(fn (CustomerSubscriptionLine $line) => $line->discountable && isset($amounts[$line->id]))
            ->map(fn (CustomerSubscriptionLine $line) => $amounts[$line->id])->all();
        $gross   = Decimal::sum($amounts);

        return [
            ...$partial,
            'bill_on' => $this->billsAlone($subscription) ? $partial['starts_on'] : $this->firstPeriodBillOn($subscription),
            'amount'  => bcsub($gross, $this->off($subscription, Decimal::sum($taking), $partial), 2),
        ];
    }

    /** $amount for $partial's days: times the days over the period's, to the cent. */
    private function share(string $amount, array $partial): string
    {
        return Decimal::round(bcdiv(bcmul($amount, (string) $partial['days'], 10), (string) $partial['of_days'], 10));
    }
}
