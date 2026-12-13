<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanVersion;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange as Change;
use App\Models\User\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * What a price change comes to (Doc 20 section 20.19 - Phase E4a): a
 * subscription moved to its plan's current version as a billing period
 * begins - its lines let go and that version's taken at the quantities it
 * takes, so only their prices differ: nothing prorated, no invoice changed.
 *
 * Offered while it is active or in its trial with no change waiting, on an
 * earlier version than its plan's, where that version's lines and add-ons it
 * takes are the same items and billing models, in the same places, as its
 * own - not one with a line of its own added or gone, nor billed at another
 * interval or timing: that is more than its price.
 *
 * Its day: the first of its billing periods beginning on or after the day
 * asked - its notice days from today, or a day chosen no sooner - and not one
 * invoiced already: those keep their invoices.
 */
class CustomerSubscriptionPriceChangeQuote
{
    public function __construct(
        protected CustomerSubscriptionLineMaker $lineMaker,
        protected CustomerSubscriptionChangeQuote $changeQuote,
        protected CustomerSubscriptionSchedule $schedule,
        protected CustomerSubscriptionPeriods $reckon,
    ) {}

    /**
     * $subscription - its lines and add-ons with their items, its waiting
     * change, pauses and re-anchorings loaded - moved to $version from the
     * first period beginning on or after $from: why not, or that period's
     * first day, its lines, and what it bills each period before and after.
     * Phase E4c: as though its term is renewed ($asRenewed) - what its
     * renewal takes, where its plan's current prices are taken then.
     *
     * @return array{why: ?string, effective_on: ?string, from_amount: string, amount: ?string, lines: list<array<string, mixed>>}
     */
    public function quote(Workspace $workspace, CustomerSubscription $subscription, CustomerPlanVersion $version, string $from, bool $asRenewed = false): array
    {
        [$before] = $this->changeQuote->totals($subscription);
        $refused  = ['effective_on' => null, 'from_amount' => $before, 'amount' => null, 'lines' => []];
        $why      = $this->whyNot($workspace, $subscription, $version);

        if ($why !== null) {
            return ['why' => $why, ...$refused];
        }

        $lines = $this->lines($subscription, $version->snapshot);

        try {
            [$amount] = $this->changeQuote->totals($subscription, $lines);
        } catch (ValidationException $e) {
            // Its discount of an amount more than the new prices come to.
            return ['why' => collect($e->errors())->flatten()->first(), ...$refused];
        }

        $on   = $this->startOn($subscription, $from);
        // Phase E4b: not from the day its term ends, where it is not renewed - it keeps its prices to its end.
        $term = $asRenewed || $subscription->renews() ? null : $this->reckon->term($subscription);

        if ($term !== null && $on >= $term['renews_on']) {
            return ['why' => "Its term ends on {$this->day($workspace, $term['ends_on'])} and it is not renewed: it keeps version {$subscription->plan_version}.", ...$refused];
        }

        return ['why' => null, 'effective_on' => $on, 'from_amount' => $before, 'amount' => $amount, 'lines' => $lines];
    }

    /** The first day of its first billing period beginning on or after $from - not one invoiced already. */
    public function startOn(CustomerSubscription $subscription, string $from): string
    {
        $anchor = $subscription->anchor_date->toDateString();
        $day    = $anchor;

        if ($from > $anchor) {
            [, $start, $end] = $this->schedule->periodAt($subscription, $from);
            $day             = $start->toDateString() === $from ? $from : $end->addDay()->toDateString();
        }

        if ($subscription->next_invoice_date !== null) {
            $day = max($day, $this->reckon->next($subscription)['starts_on']);
        }

        return $day;
    }

    /** Why $subscription is not moved to $version's prices - none: it is. */
    private function whyNot(Workspace $workspace, CustomerSubscription $subscription, CustomerPlanVersion $version): ?string
    {
        $was     = (int) $subscription->plan_version;
        $waiting = $subscription->waitingChange;

        if ($subscription->status !== CustomerSubscription::ACTIVE && ! $subscription->isTrialing()) {
            return match (true) {
                $subscription->isCancelling() => "It is to be cancelled on {$this->day($workspace, $subscription->cancels_on->toDateString())}: keep it first.",
                $subscription->isPaused()     => 'It is paused: resume it first.',
                default                       => 'It is not active.',
            };
        }

        $snapshot = $version->snapshot;
        $billing  = [(int) ($snapshot['interval_count'] ?? 0), (string) ($snapshot['interval_unit'] ?? ''), (string) ($snapshot['timing'] ?? '')];

        return match (true) {
            $was >= $version->version => "It is on version {$was} already.",
            $waiting !== null         => ucfirst($this->kindOf($waiting))." {$waiting->number} waits for {$this->day($workspace, $waiting->effective_on->toDateString())}: cancel it first, to make another.",
            $billing !== [(int) $subscription->interval_count, (string) $subscription->interval_unit, (string) $subscription->timing]
                => "Version {$version->version} is billed ".CustomerPlan::billedLabel(...$billing).', not as it is: more than its price changes. It keeps version '.$was.'.',
            ! $this->sameLines($subscription, $snapshot) => "Version {$version->version} changes its lines, not only their prices: it keeps version {$was}.",
            default                   => null,
        };
    }

    /** Whether $snapshot has each of its lines, and each add-on it takes, in the same place, of the same item and billing model - and no other line. */
    private function sameLines(CustomerSubscription $subscription, array $snapshot): bool
    {
        $lines  = array_values($snapshot['lines'] ?? []);
        $addons = array_values($snapshot['addons'] ?? []);
        $same   = fn ($line, ?array $at) => $at !== null && (int) $at['item_id'] === (int) $line->item_id && $at['billing_model'] === $line->billing_model;

        if ($subscription->lines->count() !== count($lines) || $subscription->lines->pluck('plan_position')->unique()->count() !== count($lines)) {
            return false;
        }

        return $subscription->lines->every(fn ($line) => $same($line, $lines[$line->plan_position] ?? null))
            && $subscription->addons->every(fn ($addon) => $same($addon, $addons[$addon->plan_position] ?? null));
    }

    /**
     * Its lines as a plan change says them (CustomerSubscriptionChanges::
     * apply): each of its own let go, and its version line taken in its place
     * - at the quantity it takes where priced by quantity, the version's
     * otherwise - with what each then comes to.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(CustomerSubscription $subscription, array $snapshot): array
    {
        $rows  = [];
        $taken = [];

        foreach ($subscription->lines->concat($subscription->addons) as $line) {
            $addon = (bool) $line->is_addon;
            $name  = $line->item?->name ?? $line->description ?? '';
            $make  = $this->lineMaker->make($snapshot[$addon ? 'addons' : 'lines'][$line->plan_position], (int) $line->plan_position, (string) $line->quantity, 'lines', $addon, (int) $line->position);

            $rows[] = [
                'line_id'       => $line->id,
                'addon'         => $addon,
                'plan_position' => $line->plan_position,
                'item_id'       => $line->item_id,
                'name'          => $name,
                'unit'          => $line->item?->unit,
                'billing_model' => $line->billing_model,
                'discountable'  => (bool) $line->discountable,
                'from'          => (string) $line->quantity,
                'to'            => null,
                'from_amount'   => $line->amount === null ? null : (string) $line->amount,
                'to_amount'     => null,
                'make'          => null,
            ];
            $taken[] = [
                'line_id'       => null,
                'addon'         => $addon,
                'plan_position' => $make['plan_position'],
                'item_id'       => $make['item_id'],
                'name'          => $name,
                'unit'          => $line->item?->unit,
                'billing_model' => $make['billing_model'],
                'discountable'  => $make['discountable'],
                'from'          => null,
                'to'            => $make['quantity'],
                'from_amount'   => null,
                'to_amount'     => $make['amount'],
                'make'          => $make,
            ];
        }

        return [...$rows, ...$taken];
    }

    /** "Price change", "Plan change" or "Change": its waiting change, as a refusal names it. */
    private function kindOf(Change $change): string
    {
        return match (true) {
            $change->isPriceChange() => 'price change',
            $change->isPlanChange()  => 'plan change',
            default                  => 'change',
        };
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
