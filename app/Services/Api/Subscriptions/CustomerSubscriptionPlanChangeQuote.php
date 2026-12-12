<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanLine;
use App\Models\User\CustomerPlanVersion;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange as Change;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerPlanRepository;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\WorkspaceAccess;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What moving a subscription to another plan comes to (Doc 20 section 20.18 -
 * Phase E3a), worked out alike for its preview and as it is made - and, made
 * on a later day, again as it takes effect (onDay):
 *
 * - the plan: another of the business's active plans, at its current version,
 *   in the subscription's currency and billed as it is (its interval and
 *   timing) - its lines at the quantities given and its add-ons taken, as a
 *   new subscription takes them; its discount kept.
 * - when: today, on a day chosen (after today, within a year), or at its next
 *   renewal. At its next renewal alone where its plan applies a change at the
 *   next renewal, or it is billed in arrears; today alone in its trial.
 * - prorated where its policy charges or credits part of a period (Charge or
 *   credit immediately, Add to the next invoice) and it is billed in advance:
 *   for the days from the day it takes effect to the end of the billing
 *   period it falls in, the plan it leaves credited from that period's
 *   invoice, as a cancellation's unused days are
 *   (CustomerSubscriptionCancellationCredit), and the new plan's recurring
 *   lines charged, as D2a prorates partial days - their share of what they
 *   come to each period, its discount alike. Nothing is prorated in its trial,
 *   before its first period, under No proration or Apply at the next renewal,
 *   billed in arrears, or as a period not yet invoiced begins: that period is
 *   billed on the new plan.
 * - a one-time add-on taken with it is charged once, as Phase D2b's are; the
 *   new plan's own one-time lines are billed by its first invoice, while that
 *   is to come.
 * - whether it then bills more each period (an upgrade), less (a downgrade)
 *   or the same, after its discount.
 */
class CustomerSubscriptionPlanChangeQuote
{
    use RefusesConflicts;

    /** Prorated by days: what is billed each period by its price, not by its usage, nor once. */
    private const NOT_PRORATED = [CustomerPlan::METERED, CustomerPlan::ONE_TIME];

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerPlanRepository $plans,
        protected CustomerSubscriptionSettingRepository $settings,
        protected CustomerSubscriptionSchedule $schedule,
        protected CustomerSubscriptionLineMaker $lineMaker,
        protected CustomerSubscriptionChangeQuote $changeQuote,
        protected CustomerSubscriptionCancellationCredit $credits,
        protected CustomerSubscriptionProration $proration,
        protected WorkspaceAccess $access,
    ) {}

    /**
     * $data (ChangeCustomerSubscriptionPlanRequest) on $subscription - its
     * plan, lines, add-ons and their items loaded - as its change $number
     * made by $user on the business's $today.
     */
    public function quote(Workspace $workspace, CustomerSubscription $subscription, User $user, array $data, string $today, int $number): array
    {
        [$plan, $version] = $this->planOf($workspace, $subscription, $data);

        $snapshot = $version->snapshot;
        $made     = [...$this->lineMaker->linesOf($snapshot['lines'] ?? [], $data['lines'] ?? []), ...$this->lineMaker->addonsOf($snapshot['addons'] ?? [], $data['addons'] ?? [])];
        $items    = $this->subscriptions->itemsFor($workspace, array_values(array_unique(array_column($made, 'item_id'))));

        $this->checkActive($workspace, $made, $items);
        $this->fail('confirmed', $this->settings->forWorkspace($workspace)->plan_change_confirmation && ! ($data['confirmed'] ?? false)
            ? 'A plan change needs the customer\'s confirmation: tick it once they have confirmed it, and say how.'
            : null);

        $renewal = $this->changeQuote->nextRenewal($subscription, $today);
        $on      = $this->when($subscription, $data, $today, $renewal);
        $lines   = $this->lines($subscription, $made, $items);

        // What it bills each period after its discount - before, and on the new plan.
        [$from]              = $this->changeQuote->totals($subscription);
        [$amount, $discount] = $this->changeQuote->totals($subscription, $lines);

        $billed = $this->billed($workspace, $subscription, $user, $lines, $on, $number, $data['effective'] === Change::NOW);
        $next   = $subscription->next_invoice_date?->toDateString();
        $after  = $billed['until'] === null ? null : CarbonImmutable::parse($billed['until'])->addDay()->toDateString();

        return [
            'number'          => $number,
            'effective'       => $data['effective'],
            'effective_on'    => $on,
            'next_renewal'    => $renewal,
            'proration'       => $subscription->proration,
            'from_plan'       => ['id' => (int) $subscription->customer_plan_id, 'code' => $subscription->plan?->code, 'name' => $subscription->plan?->name, 'version' => (int) $subscription->plan_version],
            'to_plan'         => ['id' => $plan->id, 'code' => $plan->code, 'name' => $plan->name, 'version' => $version->version],
            'direction'       => self::direction($from, $amount),
            'from_amount'     => $from,
            'amount'          => $amount,
            'discount_amount' => $discount,
            'lines'           => $lines,
            ...$billed,
            // Its charges waiting for its next invoice: the first after the period it takes effect in.
            'next_invoice_on' => $after !== null && ($next === null || $after > $next) ? $after : ($data['effective'] === Change::RENEWAL ? $renewal : $next),
            'confirmed'       => (bool) ($data['confirmed'] ?? false),
            'confirmation'    => trim((string) ($data['confirmation'] ?? '')) ?: null,
        ];
    }

    /**
     * As $change - a plan change waiting for its day - takes effect on that
     * day: what it credits and charges then, worked out as quote() does,
     * nothing refused - what cannot be credited saying why (credit_why).
     */
    public function onDay(Workspace $workspace, CustomerSubscription $subscription, Change $change): array
    {
        return $this->billed($workspace, $subscription, null, $change->lines, $change->effective_on->toDateString(), $change->number, false);
    }

    /** Whether it bills more each period, after its discount, than $from: an upgrade - less, a downgrade. */
    public static function direction(string $from, string $to): string
    {
        return match (bccomp($to, $from, 2)) {
            1       => Change::UPGRADE,
            -1      => Change::DOWNGRADE,
            default => Change::SAME,
        };
    }

    /**
     * What it credits and charges taking effect on $on with $lines (lines()):
     * the period it prorates, or why nothing is; the credit of the plan it
     * leaves, from that period's invoice - on a day ahead whose invoice cannot
     * credit it yet, an estimate, worked out from it as it takes effect; the
     * new plan's charges, and how they are billed. $now: made today by $user,
     * refused where it cannot be credited at once. $user none: taking effect
     * on its day - nothing refused.
     */
    private function billed(Workspace $workspace, CustomerSubscription $subscription, ?User $user, array $lines, string $on, int $number, bool $now): array
    {
        [$period, $why] = $this->periodOf($subscription, $on);
        // A period that billed nothing has nothing to credit.
        $credit   = $period === null || $period['row']?->status === CustomerSubscriptionPeriod::NOTHING ? null : $this->credits->quote($subscription, $on, CustomerSubscriptionCancellationCredit::CHANGED);
        $credits  = $credit !== null && $credit['invoice'] !== null ? $credit['lines'] : [];
        $estimate = null;

        if ($credit !== null && $credit['invoice'] === null) {
            if ($now) {
                $this->refuse("{$credit['why']} Or change its plan at its next renewal.");
            }

            $estimate = $user === null ? null : $this->proration->net($subscription, $period);
        }

        if ($user !== null && ($credits !== [] || ! Decimal::isZero($estimate ?? '0')) && ! $this->access->allows($user, $workspace, CustomerSubscriptionChangeQuote::CREDITS)) {
            $this->refuse(($now ? 'Changing its plan today' : 'Changing its plan on that day').' credits its days on its old plan, which needs Process Credits and Refunds. Change it at its next renewal instead.');
        }

        $charges = [
            ...($period === null ? [] : $this->charges($workspace, $subscription, $lines, $period, $number)),
            ...$this->once($subscription, $lines, $number),
        ];

        return [
            'not_prorated'     => $why,
            'period'           => $period === null ? null : array_diff_key($period, ['row' => true]),
            // The last day of the period it takes effect in - its charges' own invoice's.
            'until'            => $period['ends_on'] ?? null,
            'credit'           => $credits === [] ? null : ['invoice' => $credit['invoice'], 'lines' => $credits],
            'credit_why'       => $credits === [] && $estimate === null ? ($credit['why'] ?? null) : null,
            'credit_estimated' => $estimate !== null,
            'credit_amount'    => $estimate ?? Decimal::sum(array_column($credits, 'net')),
            'adjustments'      => [...array_map(fn (array $line) => ['kind' => Change::CREDIT, ...$line], $credits), ...$charges],
            'charge_amount'    => Decimal::sum(array_column($charges, 'net')),
            // Under Charge immediately, taking effect within a period begun: at once - a one-time add-on alone too.
            'charges'          => $charges === [] ? null : ($period !== null && $subscription->proration === CustomerPlan::PRORATE_IMMEDIATE ? 'now' : 'next_invoice'),
        ];
    }

    /** The plan $data asks for and its current version - refused unless it may take $subscription. @return array{0: CustomerPlan, 1: CustomerPlanVersion} */
    private function planOf(Workspace $workspace, CustomerSubscription $subscription, array $data): array
    {
        $plan = $this->subscriptions->planFor($workspace, (int) $data['customer_plan_id']);

        $this->fail('customer_plan_id', match (true) {
            $plan === null                                       => 'Choose one of your plans.',
            $plan->id === (int) $subscription->customer_plan_id => "It is on {$plan->name} already: choose another plan.",
            $plan->status !== CustomerPlan::ACTIVE               => "{$plan->name} is not active: only an active plan takes subscriptions.",
            default                                              => null,
        });
        $this->fail('plan_version', (int) $data['plan_version'] === $plan->version ? null : "{$plan->name} is now version {$plan->version}. Look at its lines again.");

        $version  = $this->plans->latestVersion($plan) ?? $this->refuse("{$plan->name} has no version to take.");
        $snapshot = $version->snapshot;
        $count    = (int) ($snapshot['interval_count'] ?? $plan->interval_count);
        $unit     = $snapshot['interval_unit'] ?? $plan->interval_unit;
        $timing   = $snapshot['timing'] ?? $plan->timing;
        $currency = $snapshot['currency'] ?? $plan->currency;
        $billed   = fn (int $count, string $unit, string $timing) => lcfirst(CustomerPlan::intervalLabel($count, $unit)).($timing === CustomerPlan::IN_ARREARS ? ' in arrears' : ' in advance');

        $this->fail('customer_plan_id', match (true) {
            $currency !== $subscription->currency => "{$plan->name} is in {$currency}: a subscription keeps its currency ({$subscription->currency}).",
            $count !== (int) $subscription->interval_count || $unit !== $subscription->interval_unit || $timing !== $subscription->timing
                => "{$plan->name} is billed {$billed($count, $unit, $timing)}: choose one billed as {$subscription->number} is, {$billed((int) $subscription->interval_count, $subscription->interval_unit, $subscription->timing)}.",
            default                               => null,
        });

        return [$plan, $version];
    }

    /** Refused while an item or usage metric on $made is inactive, as an activation is. */
    private function checkActive(Workspace $workspace, array $made, Collection $items): void
    {
        $metrics = $this->subscriptions->metricsFor($workspace, array_values(array_filter(array_column($made, 'usage_metric_id'))));
        $item    = collect($made)->first(fn (array $line) => ! ($items->get($line['item_id'])?->is_active ?? false));
        $metric  = collect($made)->first(fn (array $line) => $line['usage_metric_id'] !== null && ! ($metrics->get($line['usage_metric_id'])?->is_active ?? false));

        $this->fail('customer_plan_id', match (true) {
            $item !== null   => ($items->get($item['item_id'])?->name ?? 'An item on it').' is inactive. Make it active first.',
            $metric !== null => ($metrics->get($metric['usage_metric_id'])?->name ?? 'A usage metric on it').' is inactive. Make it active first.',
            default          => null,
        });
    }

    /** The day it takes effect - refused where its plan, its billing or its trial does not allow the choice. */
    private function when(CustomerSubscription $subscription, array $data, string $today, ?string $renewal): string
    {
        $effective = $data['effective'];
        $trial     = $subscription->isTrialing();
        $only      = match (true) {
            $trial                                                          => null,
            $subscription->proration === CustomerPlan::PRORATE_NEXT_RENEWAL => 'Its plan applies a change at the next renewal.',
            $subscription->timing === CustomerPlan::IN_ARREARS              => 'It is billed in arrears: its period is billed whole as it ends.',
            default                                                         => null,
        };

        // Before its first period nothing is billed yet: today then, whatever its plan applies a change at.
        $this->fail('effective', match (true) {
            $trial && $effective !== Change::NOW                                                                 => 'In its trial a plan change takes effect at once: nothing is billed until it ends.',
            $only !== null && $effective === Change::DATE                                                        => "{$only} Change its plan at its next renewal.",
            $only !== null && $effective === Change::NOW && $today >= $subscription->anchor_date->toDateString() => "{$only} Change its plan at its next renewal.",
            default                                                                                              => null,
        });

        if ($effective !== Change::DATE) {
            return $effective === Change::NOW ? $today : $renewal;
        }

        $day = (string) $data['effective_on'];

        $this->fail('effective_on', match (true) {
            $day <= $today                                                    => 'Choose a day after today: to change it today, choose Today.',
            $day > CarbonImmutable::parse($today)->addYear()->toDateString() => 'Choose a day within a year from today.',
            default                                                           => null,
        });

        return $day;
    }

    /**
     * The billing period it prorates taking effect on $on, its days from
     * $on - or none, and why nothing is prorated.
     *
     * @return array{0: ?array, 1: ?string}
     */
    private function periodOf(CustomerSubscription $subscription, string $on): array
    {
        if ($subscription->isTrialing() || $on < $subscription->anchor_date->toDateString()) {
            return [null, $subscription->isTrialing() ? 'trial' : 'first_period'];
        }

        if ($subscription->timing === CustomerPlan::IN_ARREARS || ! in_array($subscription->proration, [CustomerPlan::PRORATE_IMMEDIATE, CustomerPlan::PRORATE_NEXT_INVOICE], true)) {
            return [null, $subscription->timing === CustomerPlan::IN_ARREARS ? 'arrears' : 'policy'];
        }

        // Phase E2b: as a pause that extended its term re-anchored it - a period extended counts its own days.
        [$sequence, $start, $end, $own] = $this->schedule->periodAt($subscription, $on);
        $row = $this->periods->findBySequence($subscription, $sequence);

        // As a period begins, before it is invoiced: billed on the new plan.
        if ($start->toDateString() === $on && $row?->status !== CustomerSubscriptionPeriod::INVOICED) {
            return [null, 'period_start'];
        }

        return [[
            'reference' => "{$subscription->number}/".($sequence + 1),
            'starts_on' => $start->toDateString(),
            'ends_on'   => $end->toDateString(),
            'days'      => min((int) CarbonImmutable::parse($on)->diffInDays($end) + 1, $own),
            'of_days'   => $own,
            'row'       => $row,
        ], null];
    }

    /**
     * Its lines as the change keeps them: each it has let go, then each of
     * the new plan's taken - with the line it becomes (make).
     *
     * @return list<array<string, mixed>>
     */
    private function lines(CustomerSubscription $subscription, array $made, Collection $items): array
    {
        $rows = [];

        foreach ($subscription->lines->concat($subscription->addons) as $line) {
            $rows[] = [
                'line_id'       => $line->id,
                'addon'         => (bool) $line->is_addon,
                'plan_position' => $line->plan_position,
                'item_id'       => $line->item_id,
                'name'          => $line->item?->name ?? $line->description ?? '',
                'unit'          => $line->item?->unit,
                'billing_model' => $line->billing_model,
                'discountable'  => (bool) $line->discountable,
                'from'          => (string) $line->quantity,
                'to'            => null,
                'from_amount'   => $line->amount === null ? null : (string) $line->amount,
                'to_amount'     => null,
                'make'          => null,
            ];
        }

        foreach ($made as $line) {
            $item   = $items->get($line['item_id']);
            $rows[] = [
                'line_id'       => null,
                'addon'         => $line['is_addon'],
                'plan_position' => $line['plan_position'],
                'item_id'       => $line['item_id'],
                'name'          => $item?->name ?? $line['description'] ?? '',
                'unit'          => $item?->unit,
                'billing_model' => $line['billing_model'],
                'discountable'  => $line['discountable'],
                'from'          => null,
                'to'            => $line['quantity'],
                'from_amount'   => null,
                'to_amount'     => $line['amount'],
                'make'          => $line,
            ];
        }

        return $rows;
    }

    /**
     * The new plan's recurring lines and add-ons for $period's days from the
     * day it takes effect: what they come to each period, times the days over
     * the period's, to the cent, shared over them by what each comes to - its
     * discount off them, prorated alike (Phase D2a's rule).
     *
     * @return list<array<string, mixed>>
     */
    private function charges(Workspace $workspace, CustomerSubscription $subscription, array $lines, array $period, int $number): array
    {
        $taken = array_filter($lines, fn (array $line) => $line['make'] !== null && ! in_array($line['billing_model'], self::NOT_PRORATED, true));

        if ($taken === []) {
            return [];
        }

        $keys   = array_keys($taken);
        $each   = array_map(fn (array $line) => (string) $line['to_amount'], array_values($taken));
        $total  = Decimal::round(bcdiv(bcmul(Decimal::sum($each), (string) $period['days'], 10), (string) $period['of_days'], 10));
        $shares = array_combine($keys, Decimal::shares($total, $each));
        $taking = array_values(array_filter($keys, fn (int $key) => $taken[$key]['discountable'] && ! Decimal::isZero($shares[$key])));
        $off    = $this->proration->off($subscription, Decimal::sum(array_map(fn (int $key) => $shares[$key], $taking)), $period);
        $offs   = array_combine($taking, Decimal::shares($off, array_map(fn (int $key) => $shares[$key], $taking)));
        $from   = CarbonImmutable::parse($period['ends_on'])->subDays($period['days'] - 1)->toDateString();
        $every  = lcfirst(CustomerPlan::intervalLabel((int) $subscription->interval_count, $subscription->interval_unit));
        $rows   = [];

        foreach ($taken as $at => $line) {
            if (Decimal::isZero($shares[$at])) {
                continue;
            }

            $discount = $offs[$at] ?? '0.00';
            $rows[]   = [
                'kind'        => Change::CHARGE,
                'row'         => $at,
                'line_id'     => null,
                'item_id'     => $line['item_id'],
                'name'        => $line['name'],
                'unit'        => $line['unit'],
                'quantity'    => '1',
                'unit_price'  => $shares[$at],
                'full_price'  => (string) $line['to_amount'],
                'amount'      => $shares[$at],
                'discount'    => $discount,
                'net'         => bcsub($shares[$at], $discount, 2),
                'description' => implode("\n", array_filter([
                    $line['make']['description'],
                    "New plan: {$period['days']} of {$period['of_days']} days of {$this->eachPeriod($subscription, $line)} {$every}",
                    "{$subscription->number}: change {$number}, {$this->day($workspace, $from)} to {$this->day($workspace, $period['ends_on'])}",
                ])),
            ];
        }

        return $rows;
    }

    /**
     * The one-time add-ons it takes, each charged in full once - none while
     * its first invoice, which bills its one-time lines, is still to come.
     *
     * @return list<array<string, mixed>>
     */
    private function once(CustomerSubscription $subscription, array $lines, int $number): array
    {
        $rows = [];

        foreach ($lines as $at => $line) {
            if ($line['make'] === null || ! $line['addon'] || $line['billing_model'] !== CustomerPlan::ONE_TIME) {
                continue;
            }

            if ($rows === [] && ! $this->periods->billedAny($subscription)) {
                return [];
            }

            $kind   = $line['make']['charge_kind'] !== 'other' ? (CustomerPlanLine::CHARGE_KINDS[$line['make']['charge_kind']] ?? null) : null;
            $rows[] = [
                'kind'        => Change::ONCE,
                'row'         => $at,
                'line_id'     => null,
                'item_id'     => $line['item_id'],
                'name'        => $line['name'],
                'unit'        => $line['unit'],
                'quantity'    => $line['to'],
                'unit_price'  => $line['make']['unit_price'],
                'full_price'  => $line['make']['unit_price'],
                'amount'      => (string) $line['to_amount'],
                'discount'    => '0.00',
                'net'         => (string) $line['to_amount'],
                'description' => implode("\n", array_filter([$line['make']['description'], $kind, "{$subscription->number}: change {$number}, once"])),
            ];
        }

        return $rows;
    }

    /** "3 at USD 10.00, USD 30.00": what a line of the new plan comes to each period. */
    private function eachPeriod(CustomerSubscription $subscription, array $line): string
    {
        $money    = fn (string $amount) => "{$subscription->currency} ".number_format((float) $amount, 2);
        $quantity = str_contains((string) $line['to'], '.') ? rtrim(rtrim((string) $line['to'], '0'), '.') : (string) $line['to'];

        return match ($line['billing_model']) {
            CustomerPlan::PER_UNIT                        => "{$quantity} at {$money((string) $line['make']['unit_price'])}, {$money((string) $line['to_amount'])}",
            CustomerPlan::GRADUATED, CustomerPlan::VOLUME => "{$quantity} by its tiers, {$money((string) $line['to_amount'])}",
            default                                       => $money((string) $line['to_amount']),
        };
    }

    /** Refused at $field with $message - none, nothing refused. */
    private function fail(string $field, ?string $message): void
    {
        if ($message !== null) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
