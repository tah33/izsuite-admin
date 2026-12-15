<?php

namespace App\Services\Documents;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanLine;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionLine;
use App\Models\User\Workspace;
use App\Repositories\User\SalesSettingRepository;
use App\Services\Api\Sales\SalesSnapshots;
use App\Services\Api\Subscriptions\CustomerSubscriptionSchedule;
use App\Services\Shared\BusinessCalendar;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What a subscription's confirmation shows (Doc 20 section 20.29 - Phase
 * H3), written as its template writes dates and money: its customer, at the
 * subscription's own billing address where it names one; its facts - where
 * it stands, its plan and start, how it is billed, its payment terms, this
 * period and the next invoice, its trial, term and renewal, how it ends
 * where it does, and the customer's reference; each line and add-on with how
 * it is priced and what it comes to; and what each period comes to before
 * tax, and what is charged once. Where it stands is said as the customer's
 * portal says it. Never the business's own notes. Expects it as
 * CustomerSubscriptionRepository::loadForDocument() loads it.
 */
class CustomerSubscriptionSheet
{
    public function __construct(
        protected BusinessCalendar $calendar,
        protected SalesSnapshots $salesSnapshots,
        protected SalesSettingRepository $salesSettings,
        protected CustomerSubscriptionSchedule $schedule,
    ) {}

    /** The customer as they are now, at the subscription's own billing address where it names one. */
    public function customer(CustomerSubscription $subscription): array
    {
        $customer = $this->salesSnapshots->customer($subscription->contact);

        if ($own = $subscription->billing_address) {
            $customer['billing_address'] = $this->salesSnapshots->addressLines($own);
        }

        return $customer;
    }

    /** Across one that has ended: how it ended. */
    public function stamp(CustomerSubscription $subscription): ?string
    {
        return match ($subscription->status) {
            CustomerSubscription::CANCELLED => 'Cancelled',
            CustomerSubscription::EXPIRED   => 'Expired',
            default                         => null,
        };
    }

    /** @return list<array{0: string, 1: string}> its facts, beside the customer */
    public function facts(Workspace $workspace, CustomerSubscription $subscription, DocumentFormat $format): array
    {
        $date   = fn (CarbonInterface|string $day) => $format->date(is_string($day) ? $day : $day->toDateString());
        $status = $subscription->status;
        $ended  = $subscription->hasEnded();
        $paused = $status === CustomerSubscription::PAUSED;
        $period = $ended || $paused || $status === CustomerSubscription::TRIALING
            ? null : $this->schedule->periodAt($subscription, $this->calendar->today($workspace)->toDateString());
        $next   = $ended || $paused ? null : $subscription->next_invoice_date;
        $term   = $ended ? null : $this->schedule->term($subscription);
        $terms  = (int) ($subscription->payment_terms ?? $subscription->contact?->customer_payment_terms ?? $this->salesSettings->forWorkspace($workspace)->payment_terms);

        return array_values(array_filter([
            ['Status', $this->standing($subscription)],
            ['Plan', $subscription->plan?->name],
            ['Started', $date($subscription->start_date)],
            ['Billed', ucfirst(CustomerPlan::billedLabel($subscription->interval_count, $subscription->interval_unit, $subscription->timing))],
            ['Currency', $subscription->currency],
            ['Payment Terms', $terms === 0 ? 'Due on Receipt' : "{$terms} days"],
            $status === CustomerSubscription::TRIALING ? ['Trial Ends', $date($subscription->trial_end_date)] : null,
            $period ? ['This Period', $date($period[1]).' - '.$date($period[2])] : null,
            $next && ($subscription->cancels_on === null || $next->lte($subscription->cancels_on)) ? ['Next Invoice', $date($next)] : null,
            $term ? ['Term', CustomerPlan::termLabel($subscription->term_periods, $subscription->interval_count, $subscription->interval_unit)
                .': '.$date($term['starts_on']).' - '.$date($term['ends_on'])] : null,
            $term ? ['Renewal', match (true) {
                $status === CustomerSubscription::CANCELLATION_SCHEDULED => 'Not renewed',
                $subscription->renews() => 'Renews on '.$date($term['renews_on']),
                default => 'Ends unless renewed',
            }] : null,
            $paused && $subscription->pause ? ['Paused Since', $date($subscription->pause->paused_on)] : null,
            $paused && $subscription->pause?->resumes_on ? ['Resumes On', $date($subscription->pause->resumes_on)] : null,
            $status === CustomerSubscription::CANCELLATION_SCHEDULED && $subscription->cancels_on ? ['Cancels On', $date($subscription->cancels_on)] : null,
            $ended && $subscription->ended_at ? ['Ended', $date($subscription->ended_at->copy()->setTimezone($this->calendar->timezone($workspace))->toDateString())] : null,
            filled($subscription->customer_reference) ? ['Your Reference', $subscription->customer_reference] : null,
        ], fn (?array $fact) => $fact !== null && filled($fact[1])));
    }

    /** @return list<array{0: ?string, 1: list<array{name: string, detail: ?string, amount: string}>}> its lines, then its add-ons under their caption */
    public function groups(CustomerSubscription $subscription, DocumentFormat $format): array
    {
        $rows = fn (Collection $lines) => $lines->map(fn (CustomerSubscriptionLine $line) => $this->line($line, $subscription->currency, $format))->values()->all();

        return array_values(array_filter([
            [null, $rows($subscription->lines)],
            ['Add-ons', $rows($subscription->addons)],
        ], fn (array $group) => $group[1] !== []));
    }

    /** @return list<array{0: string, 1: string, 2: bool}> what each period comes to before tax - after its discount - and what is charged once */
    public function totals(CustomerSubscription $subscription, DocumentFormat $format): array
    {
        $money    = fn (string $amount) => $format->money($amount, $subscription->currency);
        $discount = (string) $subscription->discount_amount;
        $once     = Decimal::sum($subscription->lines->concat($subscription->addons)
            ->filter(fn (CustomerSubscriptionLine $line) => $line->billing_model === CustomerPlan::ONE_TIME)
            ->map(fn (CustomerSubscriptionLine $line) => (string) $line->amount));
        $off      = bccomp($discount, '0', 2) > 0;

        return array_values(array_filter([
            $off ? ['Subtotal', $money(bcadd((string) $subscription->amount, $discount, 2)), false] : null,
            $off ? [$subscription->discount_type === CustomerSubscription::PERCENT
                ? 'Discount ('.rtrim(rtrim((string) $subscription->discount_value, '0'), '.').'%)' : 'Discount', $money("-{$discount}"), false] : null,
            ['Each Period, Before Tax', $money((string) $subscription->amount), true],
            bccomp($once, '0', 2) > 0 ? ['Once, Before Tax', $money($once), false] : null,
        ]));
    }

    /** @return list<array{0: string, 1: string}> under the totals, while it is billed: that its amounts are before tax */
    public function texts(CustomerSubscription $subscription): array
    {
        return $subscription->hasEnded() ? [] : [['Taxes', 'Amounts are before tax. Each invoice adds the taxes that apply.']];
    }

    /** Where it stands, as the customer's portal says it (CustomerPortalScreen). */
    private function standing(CustomerSubscription $subscription): string
    {
        return match (true) {
            $subscription->dunning === CustomerSubscription::SUSPENDED => 'Suspended',
            $subscription->dunning === CustomerSubscription::PAST_DUE  => 'Past due',
            $subscription->status === CustomerSubscription::TRIALING   => 'Trial',
            $subscription->status === CustomerSubscription::PAUSED     => 'Paused',
            $subscription->status === CustomerSubscription::CANCELLATION_SCHEDULED => 'Ending',
            $subscription->status === CustomerSubscription::EXPIRED    => 'Expired',
            $subscription->status === CustomerSubscription::CANCELLED  => 'Cancelled',
            default => 'Active',
        };
    }

    /** @return array{name: string, detail: ?string, amount: string} a line or add-on: what it is, how it is priced, and what it comes to - as the portal says it */
    private function line(CustomerSubscriptionLine $line, string $currency, DocumentFormat $format): array
    {
        $money    = fn (string|float|null $amount) => $format->money($amount === null ? null : (string) $amount, $currency);
        $quantity = $line->quantity === null ? '' : $format->quantity((string) $line->quantity);
        $unit     = $line->usageMetric?->unit ?: 'unit';
        $amount   = $line->amount === null ? '' : $money($line->amount);

        [$detail, $amount] = match ($line->billing_model) {
            CustomerPlan::PER_UNIT => ["{$quantity} × ".$money($line->unit_price), $amount],
            CustomerPlan::GRADUATED, CustomerPlan::VOLUME => ["{$quantity} at tiered prices", $amount],
            CustomerPlan::METERED  => ['By use'.($line->usageMetric ? " of {$line->usageMetric->name}" : '')
                .($line->tiers ? ', at tiered prices' : ($line->unit_price !== null ? ', '.$money($line->unit_price)." a {$unit}" : ''))
                .(bccomp((string) $line->included_quantity, '0', 3) > 0 ? ', '.$format->quantity((string) $line->included_quantity)." {$unit} included" : ''), 'By use'],
            CustomerPlan::ONE_TIME => [CustomerPlanLine::CHARGE_KINDS[$line->charge_kind] ?? 'One-time charge', "{$amount} once"],
            default                => [null, $amount],
        };

        return ['name' => $line->description ?: ($line->item?->name ?? 'Charge'), 'detail' => $detail, 'amount' => $amount];
    }
}
