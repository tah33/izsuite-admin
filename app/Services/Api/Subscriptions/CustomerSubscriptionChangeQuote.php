<?php

namespace App\Services\Api\Subscriptions;

use App\Enums\SalesDocumentStatus;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanLine;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange as Change;
use App\Models\User\CustomerSubscriptionLine;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerPlanRepository;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\WorkspaceAccess;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * What a change of a subscription's quantities and add-ons comes to (Doc 20
 * section 20.17 - Phase D2b), worked out alike for its preview and as it is
 * made:
 *
 * - its lines: a per-unit or tiered line's quantity, and its plan version's
 *   add-ons taken (made as a draft's are), let go, or at another quantity;
 * - when: today, or its next renewal - the first day of its next billing
 *   period. At its next renewal alone under Apply at the next renewal,
 *   billed in arrears (its period is billed whole as it ends), and for a
 *   tiered line (its tiers price a period whole); today alone in its trial;
 * - made today in a period it has been invoiced for, under Charge or credit
 *   immediately or Add to the next invoice: prorated. Each line's units more
 *   or fewer - an add-on taken or let go, all of it - at its unit price for
 *   the days from today to the period's last over the period's days, the
 *   unit price prorated to the cent; its percentage discount off them as
 *   the line takes one (an amount off each period is not per unit). Metered
 *   usage is billed by its usage (Phase F). In its trial, before its first
 *   period, or under No proration, nothing is prorated.
 * - a one-time add-on taken is charged in full once - by its first invoice
 *   while that is to come, else as the change's charges are.
 * - a credit is a credit note of the line it lessens on the period's
 *   invoice: that invoice issued, the line found, under Process Credits and
 *   Refunds.
 */
class CustomerSubscriptionChangeQuote
{
    use RefusesConflicts;

    public const CREDITS = 'subscriptions.credits.process';

    /** Prorated by days: billed each period by its price. */
    private const PRORATED = [CustomerPlan::FIXED, CustomerPlan::PER_UNIT];

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerPlanRepository $plans,
        protected CustomerSubscriptionSchedule $schedule,
        protected CustomerSubscriptionLineMaker $lineMaker,
        protected CustomerSubscriptionChangeCredit $credit,
        protected WorkspaceAccess $access,
    ) {}

    /**
     * $data (ChangeCustomerSubscriptionRequest) on $subscription, its lines
     * and their items loaded, as its change $number made by $user on the
     * business's $today.
     */
    public function quote(Workspace $workspace, CustomerSubscription $subscription, User $user, array $data, string $today, int $number): array
    {
        $lines   = $this->changed($workspace, $subscription, $data);
        $renewal = $this->nextRenewal($subscription, $today);
        $only    = $this->renewalOnly($subscription, $lines, $today);
        $now     = $data['effective'] === Change::NOW;

        $this->fail('effective', match (true) {
            ! $now && $renewal === null => 'In its trial a change takes effect at once: nothing is billed until it ends.',
            $now && $only !== null      => "{$only} Make the change at its next renewal.",
            default                     => null,
        });

        // Phase E4b: not at a renewal after its term, where it is not renewed.
        $term = $now || $subscription->renews() ? null : $this->schedule->term($subscription);

        $this->fail('effective', $term !== null && $renewal !== null && $renewal >= $term['renews_on']
            ? "Its term ends on {$this->day($workspace, $term['ends_on'])} and it is not renewed: make the change now, or renew it first." : null);

        $period   = $now && ! $subscription->isTrialing() ? $this->periodOf($subscription, $today) : null;
        $prorates = $period !== null && in_array($subscription->proration, [CustomerPlan::PRORATE_IMMEDIATE, CustomerPlan::PRORATE_NEXT_INVOICE], true)
            && collect($lines)->contains(fn (array $line) => in_array($line['billing_model'], self::PRORATED, true));

        if ($prorates) {
            $this->credit->checkInvoiced($subscription, $period);
        }

        $adjustments = [
            ...($prorates ? $this->prorated($workspace, $subscription, $lines, $period, $today, $number) : []),
            ...$this->once($subscription, $lines, $number),
        ];
        $charges = array_filter($adjustments, fn (array $row) => $row['kind'] !== Change::CREDIT);
        $credits = array_filter($adjustments, fn (array $row) => $row['kind'] === Change::CREDIT);

        if ($credits !== [] && ! $this->access->allows($user, $workspace, self::CREDITS)) {
            $this->refuse('Lowering it today credits the customer, which needs Process Credits and Refunds. Make the change at its next renewal instead.');
        }

        [$amount, $discount] = $this->totals($subscription, $lines);

        return [
            'number'         => $number,
            'effective'      => $data['effective'],
            'effective_on'   => $now ? $today : $renewal,
            'next_renewal'   => $renewal,
            'proration'      => $subscription->proration,
            'not_prorated'   => match (true) {
                ! $now                      => 'renewal',
                $subscription->isTrialing() => 'trial',
                $period === null            => 'first_period',
                ! $prorates                 => 'policy',
                default                     => null,
            },
            'lines'          => $lines,
            'period'         => $prorates ? $period : null,
            // The last day of the period it is made in - a change's own invoice's.
            'until'          => $period['ends_on'] ?? null,
            'adjustments'    => array_values($adjustments),
            'charge_amount'  => Decimal::sum(array_column($charges, 'net')),
            'credit_amount'  => Decimal::sum(array_column($credits, 'net')),
            // Under Charge immediately, made today in a period begun: at once - a one-time add-on alone too.
            'charges'        => $charges === [] ? null : ($period !== null && $subscription->proration === CustomerPlan::PRORATE_IMMEDIATE ? 'now' : 'next_invoice'),
            'next_invoice_on' => $now ? $subscription->next_invoice_date?->toDateString() : $renewal,
            'credit'         => $credits === [] ? null : $this->credit->lines($subscription, $period, array_values($credits)),
            'amount'         => $amount,
            'discount_amount' => $discount,
        ];
    }

    /** The first day of its next billing period - its anchor before its first - none until it is active. */
    public function nextRenewal(CustomerSubscription $subscription, string $today): ?string
    {
        if ($subscription->status !== CustomerSubscription::ACTIVE) {
            return null;
        }

        $anchor = $subscription->anchor_date->toDateString();

        if ($today < $anchor) {
            return $anchor;
        }

        // Phase E2b: as a pause that extended its term re-anchored it.
        return $this->schedule->periodAt($subscription, $today)[2]->addDay()->toDateString();
    }

    /**
     * What it bills each period after its discount - as a subscription's
     * amount is kept (CustomerSubscriptionService::terms) - and what its
     * discount takes off, with its lines as $changed leaves them - none: as
     * they are. Phase E3a: also a plan change's, whose lines let go of every
     * line it had and take the new plan's.
     *
     * @return array{0: string, 1: string}
     */
    public function totals(CustomerSubscription $subscription, array $changed = []): array
    {
        $byLine = collect($changed)->whereNotNull('line_id')->keyBy('line_id');
        $after  = [];

        foreach ($subscription->lines->concat($subscription->addons) as $line) {
            $row = $byLine->get($line->id);

            if ($row === null || $row['to'] !== null) {
                $after[] = ['billing_model' => $line->billing_model, 'discountable' => $line->discountable, 'amount' => $row ? $row['to_amount'] : $line->amount];
            }
        }

        foreach ($changed as $row) {
            if ($row['line_id'] === null && $row['to'] !== null) {
                $after[] = ['billing_model' => $row['billing_model'], 'discountable' => $row['discountable'], 'amount' => $row['to_amount']];
            }
        }

        $amount = $this->lineMaker->recurring($after);
        $base   = $this->lineMaker->discountBase($after);
        $value  = (string) $subscription->discount_value;

        $this->fail('lines', $subscription->discount_type === CustomerSubscription::AMOUNT && bccomp($value, $base, 2) > 0
            ? "Its discount of {$subscription->currency} {$value} would be more than what takes a discount comes to then ({$subscription->currency} {$base})."
            : null);

        $discount = match ($subscription->discount_type) {
            null                         => '0.00',
            CustomerSubscription::AMOUNT => Decimal::round($value),
            default                      => Decimal::round(bcdiv(bcmul($base, $value, 6), '100', 6)),
        };

        // Phase E3a: after its discount - it was kept before it since Phase D2b, unlike a new subscription's.
        return [bcsub($amount, $discount, 2), $discount];
    }

    /**
     * Each line it changes: from and to - an add-on taken from none, let go
     * to none - with what it then comes to, an add-on taken made in full.
     *
     * @return list<array<string, mixed>>
     */
    private function changed(Workspace $workspace, CustomerSubscription $subscription, array $data): array
    {
        $offered  = array_values($this->plans->findVersion($subscription->plan, $subscription->plan_version)?->snapshot['addons'] ?? []);
        $rows     = [];
        $seen     = [];
        $position = (int) $subscription->addons->max('position');

        foreach (array_values($data['lines'] ?? []) as $at => $sent) {
            $line = $subscription->lines->firstWhere('plan_position', (int) $sent['plan_position']);

            $this->fail("lines.{$at}.plan_position", match (true) {
                $line === null                    => 'Choose one of its lines.',
                isset($seen["line{$line->id}"])   => 'Give each line once.',
                ! in_array($line->billing_model, CustomerSubscriptionLineMaker::BY_QUANTITY, true) => 'Its quantity is its plan\'s.',
                default                           => null,
            });

            $seen["line{$line->id}"] = true;
            $to                      = Decimal::round(Decimal::of((string) $sent['quantity']), 3);

            if (bccomp($to, (string) $line->quantity, 3) !== 0) {
                $rows[] = $this->row($line, (string) $line->quantity, $to);
            }
        }

        foreach (array_values($data['addons'] ?? []) as $at => $sent) {
            $index = (int) $sent['plan_position'];
            $kept  = $subscription->addons->firstWhere('plan_position', $index);

            $this->fail("addons.{$at}.plan_position", match (true) {
                ! isset($offered[$index])      => 'Choose one of its plan\'s add-ons.',
                isset($seen["addon{$index}"]) => 'Give each add-on once.',
                default                        => null,
            });

            $seen["addon{$index}"] = true;

            if ($sent['taken'] && $kept) {
                $to = isset($sent['quantity']) && in_array($kept->billing_model, CustomerSubscriptionLineMaker::BY_QUANTITY, true) ? Decimal::round(Decimal::of((string) $sent['quantity']), 3) : null;

                if ($to !== null && bccomp($to, (string) $kept->quantity, 3) !== 0) {
                    $rows[] = $this->row($kept, (string) $kept->quantity, $to);
                }
            } elseif ($sent['taken']) {
                $rows[] = $this->taken($workspace, $this->lineMaker->make($offered[$index], $index, $sent['quantity'] ?? null, "addons.{$at}.quantity", true, ++$position));
            } elseif ($kept) {
                $rows[] = $this->row($kept, (string) $kept->quantity, null);
            }
        }

        $this->fail('lines', $rows === [] ? 'Change a quantity, or take or let go of an add-on.' : null);

        return $rows;
    }

    /** An existing line's change. */
    private function row(CustomerSubscriptionLine $line, ?string $from, ?string $to): array
    {
        return [
            'line_id'       => $line->id,
            'addon'         => $line->is_addon,
            'plan_position' => $line->plan_position,
            'item_id'       => $line->item_id,
            'name'          => $line->item?->name ?? $line->description ?? '',
            'unit'          => $line->item?->unit,
            'description'   => $line->description,
            'billing_model' => $line->billing_model,
            'charge_kind'   => $line->charge_kind,
            'discountable'  => $line->discountable,
            'unit_price'    => (string) $line->unit_price,
            'from'          => $from,
            'to'            => $to,
            'from_amount'   => $line->amount === null ? null : (string) $line->amount,
            'to_amount'     => $to === null ? null : $this->lineMaker->amountAt($line->billing_model, $to, (string) $line->unit_price, $line->tiers),
            'make'          => null,
        ];
    }

    /** An add-on taken: $made, the line it becomes. */
    private function taken(Workspace $workspace, array $made): array
    {
        $item = $this->subscriptions->billedItemsFor($workspace, [$made['item_id']])->get($made['item_id']);

        return [
            'line_id'       => null,
            'addon'         => true,
            'plan_position' => $made['plan_position'],
            'item_id'       => $made['item_id'],
            'name'          => $item?->name ?? $made['description'] ?? '',
            'unit'          => $item?->unit,
            'description'   => $made['description'],
            'billing_model' => $made['billing_model'],
            'charge_kind'   => $made['charge_kind'],
            'discountable'  => $made['discountable'],
            'unit_price'    => $made['unit_price'],
            'from'          => null,
            'to'            => $made['quantity'],
            'from_amount'   => null,
            'to_amount'     => $made['amount'],
            'make'          => $made,
        ];
    }

    /** Why only at its next renewal - none: today too. In its trial, or before its first period, nothing is billed yet. */
    private function renewalOnly(CustomerSubscription $subscription, array $lines, string $today): ?string
    {
        if ($subscription->isTrialing() || $today < $subscription->anchor_date->toDateString()) {
            return null;
        }

        return match (true) {
            $subscription->proration === CustomerPlan::PRORATE_NEXT_RENEWAL => 'Its plan applies a change at the next renewal.',
            $subscription->timing === CustomerPlan::IN_ARREARS              => 'It is billed in arrears: its period is billed whole as it ends.',
            collect($lines)->contains(fn (array $line) => in_array($line['billing_model'], CustomerPlanLine::TIERED, true)) => 'A tiered line\'s tiers price a period whole.',
            default                                                         => null,
        };
    }

    /** The billing period $today falls in, and its days from $today - none before its first. */
    private function periodOf(CustomerSubscription $subscription, string $today): ?array
    {
        $anchor = $subscription->anchor_date->toDateString();

        if ($today < $anchor) {
            return null;
        }

        // Phase E2b: as a pause that extended its term re-anchored it - a period extended counts its own days, not those paused.
        [$sequence, $from, $to, $own] = $this->schedule->periodAt($subscription, $today);

        return [
            'sequence'  => $sequence,
            'reference' => "{$subscription->number}/".($sequence + 1),
            'starts_on' => $from->toDateString(),
            'ends_on'   => $to->toDateString(),
            'days'      => min((int) CarbonImmutable::parse($today)->diffInDays($to) + 1, $own),
            'of_days'   => $own,
            'row'       => $this->periods->findBySequence($subscription, $sequence),
        ];
    }

    /**
     * The change's charges and credits for the rest of $period: each line's
     * units more or fewer at its unit price prorated to the cent.
     *
     * @return list<array<string, mixed>>
     */
    private function prorated(Workspace $workspace, CustomerSubscription $subscription, array $lines, array $period, string $today, int $number): array
    {
        $percent = $subscription->discount_type === CustomerSubscription::PERCENT ? (string) $subscription->discount_value : null;
        $every   = lcfirst(CustomerPlan::intervalLabel($subscription->interval_count, $subscription->interval_unit));
        $days    = "{$this->day($workspace, $today)} to {$this->day($workspace, $period['ends_on'])}";
        $rows    = [];

        foreach ($lines as $at => $line) {
            $delta = bcsub($line['to'] ?? '0', $line['from'] ?? '0', 3);

            if (! in_array($line['billing_model'], self::PRORATED, true) || bccomp($delta, '0', 3) === 0) {
                continue;
            }

            $credit   = bccomp($delta, '0', 3) < 0;
            $quantity = $credit ? bcmul($delta, '-1', 3) : $delta;
            $price    = Decimal::round(bcdiv(bcmul($line['unit_price'], (string) $period['days'], 10), (string) $period['of_days'], 10));
            $amount   = Decimal::round(bcmul($quantity, $price, 10));
            $discount = $percent !== null && $line['discountable'] ? Decimal::round(bcdiv(bcmul($amount, $percent, 10), '100', 10)) : '0.00';
            $what     = match (true) {
                $line['from'] === null => 'Taken',
                $line['to'] === null   => 'Let go',
                default                => $this->plain($quantity).($credit ? ' fewer' : ' more'),
            };

            $rows[] = [
                'kind'        => $credit ? Change::CREDIT : Change::CHARGE,
                'row'         => $at,
                'line_id'     => $line['line_id'],
                'item_id'     => $line['item_id'],
                'name'        => $line['name'],
                'unit'        => $line['unit'],
                'quantity'    => $quantity,
                'unit_price'  => $price,
                'full_price'  => $line['unit_price'],
                'amount'      => $amount,
                'discount'    => $discount,
                'net'         => bcsub($amount, $discount, 2),
                'description' => implode("\n", array_filter([
                    $line['description'],
                    "{$what}: {$period['days']} of {$period['of_days']} days at {$subscription->currency} ".number_format((float) $line['unit_price'], 2)." each {$every}",
                    "{$subscription->number}: change {$number}, {$days}",
                ])),
            ];
        }

        return $rows;
    }

    /**
     * Its one-time add-ons taken, each charged in full once - none while its
     * first invoice, which bills its one-time lines, is still to come.
     *
     * @return list<array<string, mixed>>
     */
    private function once(CustomerSubscription $subscription, array $lines, int $number): array
    {
        $rows = [];

        foreach ($lines as $at => $line) {
            if ($line['billing_model'] !== CustomerPlan::ONE_TIME || $line['from'] !== null || $line['to'] === null) {
                continue;
            }

            if ($rows === [] && ! $this->periods->billedAny($subscription)) {
                return [];
            }

            $kind   = $line['charge_kind'] !== 'other' ? (CustomerPlanLine::CHARGE_KINDS[$line['charge_kind']] ?? null) : null;
            $rows[] = [
                'kind'        => Change::ONCE,
                'row'         => $at,
                'line_id'     => null,
                'item_id'     => $line['item_id'],
                'name'        => $line['name'],
                'unit'        => $line['unit'],
                'quantity'    => $line['to'],
                'unit_price'  => $line['unit_price'],
                'full_price'  => $line['unit_price'],
                'amount'      => (string) $line['to_amount'],
                'discount'    => '0.00',
                'net'         => (string) $line['to_amount'],
                'description' => implode("\n", array_filter([$line['description'], $kind, "{$subscription->number}: change {$number}, once"])),
            ];
        }

        return $rows;
    }

    /** Refused at $field with $message - none, nothing refused. */
    private function fail(string $field, ?string $message): void
    {
        if ($message !== null) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    /** "2.000" as a person writes it: "2". */
    private function plain(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
