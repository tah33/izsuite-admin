<?php

namespace App\Services\Api\Subscriptions;

use App\Exceptions\SubscriptionInvoiceRefused;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange as Change;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerPlanRepository;
use App\Repositories\User\CustomerSubscriptionChangeRepository;
use App\Repositories\User\CustomerSubscriptionEventRepository;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Services\Api\Sales\CreditNoteService;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Support\Facades\DB;

/**
 * An active subscription's quantities and add-ons changed (Doc 20 section
 * 20.17 - Phase D2b), under Edit Active Subscriptions - one in its trial too.
 * What it comes to is worked out by CustomerSubscriptionChangeQuote, shown
 * first (preview) and worked out again as it is made, in one transaction
 * holding its subscription:
 *
 * - today: its lines changed at once; prorated as its policy says - its
 *   charges on an invoice of their own at once ("SUB-00001/Change 1", made
 *   as its invoices are) or on its next invoice; its credits on a credit
 *   note of the period's invoice, issued at once;
 * - at its next renewal: kept as scheduled, one at a time - applied as that
 *   period starts, before its invoice is made (applyDue, by the schedule or
 *   an invoice made ahead), or cancelled until then.
 *
 * Each is kept numbered with what it changed and billed, and logged.
 *
 * Phase E3a: a plan change (CustomerSubscriptionPlanChanges) is a change of
 * its own kind, numbered with these, one at a time waiting - made, applied as
 * a period starts and cancelled here alike (cancelled under Change Plans).
 * Phase E4a: so is a price change (CustomerSubscriptionPriceChanges) -
 * applied as the period beginning on its day starts, or lapsing then when its
 * customer has not accepted it; cancelled under Manage Pricing.
 */
class CustomerSubscriptionChanges
{
    use RefusesConflicts;

    /** Phase E3a: what cancelling a waiting change needs - a plan change's, and its quantities and add-ons'. */
    public const CHANGE_PLAN = 'subscriptions.subscriptions.change_plan';

    public const EDIT = 'subscriptions.subscriptions.edit';

    /** Phase E4a: what cancelling a waiting price change needs. */
    public const PRICING = 'subscriptions.plans.pricing';

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionChangeRepository $changes,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerSubscriptionEventRepository $events,
        protected CustomerPlanRepository $plans,
        protected CustomerSubscriptionChangeQuote $quotes,
        protected CustomerSubscriptionInvoicing $invoicing,
        protected CustomerSubscriptionPeriods $reckon,
        protected CreditNoteService $creditNotes,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /** What $data would come to: nothing kept. */
    public function preview(Workspace $workspace, int $id, User $user, array $data): array
    {
        $subscription = $this->subscriptions->forChanging($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        $this->check($workspace, $subscription);

        // A preview changes nothing: no entry - nor LogApiWriteActivity's generic one for its POST.
        ActivityLogService::skipForThisRequest();

        return $this->quotes->quote($workspace, $subscription, $user, $data, $this->today($workspace), $this->changes->nextNumberOf($subscription));
    }

    /**
     * $data made: applied today - billed as it says - or scheduled for its
     * next renewal. Returns the subscription and its change.
     *
     * @return array{0: CustomerSubscription, 1: Change}
     */
    public function make(Workspace $workspace, int $id, User $user, array $data): array
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        $today = $this->today($workspace);

        [$subscription, $change, $billed] = DB::transaction(function () use ($workspace, $id, $user, $data, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            $this->check($workspace, $subscription);

            $quote  = $this->quotes->quote($workspace, $subscription, $user, $data, $today, $this->changes->nextNumberOf($subscription));
            $now    = $quote['effective'] === Change::NOW;
            $change = $this->changes->create($subscription, [
                'number'           => $quote['number'],
                'status'           => $now ? Change::APPLIED : Change::SCHEDULED,
                'effective'        => $quote['effective'],
                'effective_on'     => $quote['effective_on'],
                'proration'        => $subscription->proration,
                'lines'            => $quote['lines'],
                'period_starts_on' => $quote['period']['starts_on'] ?? null,
                'period_ends_on'   => $quote['period']['ends_on'] ?? null,
                'days'             => $quote['period']['days'] ?? null,
                'of_days'          => $quote['period']['of_days'] ?? null,
                'adjustments'      => $quote['adjustments'],
                'charge_amount'    => $quote['charge_amount'],
                'credit_amount'    => $quote['credit_amount'],
                'note'             => trim((string) ($data['note'] ?? '')) ?: null,
                'made_by'          => $user->id,
                'applied_at'       => $now ? now() : null,
            ]);

            if (! $now) {
                return [$subscription, $change, null];
            }

            $this->apply($subscription, $change);

            $billed = null;

            if ($quote['charges'] === 'now') {
                [$billed, $why] = $this->invoiceCharges($workspace, $subscription, $change, $quote['until'], $today, $user);

                if ($billed === null) {
                    $this->refuse("Its charges are invoiced at once, and their invoice could not be made: {$why}");
                }
            }

            if ($quote['credit'] !== null) {
                $this->credit($workspace, $subscription, $change, $quote, $today, $user);
            }

            return [$subscription, $change, $billed];
        });

        if ($billed !== null) {
            $this->reckon->sent($workspace, [$billed->load('subscription.contact')], null);
        }

        ActivityLogService::record('updated', $this->described($workspace, $subscription, $change->refresh()), $subscription, ['source' => 'api']);

        return [$this->subscriptions->loadShown($subscription->refresh()), $change];
    }

    /**
     * Its change $changeId, waiting for its day, cancelled - (Phase E3a) a
     * plan change under Change Plans, one of its quantities and add-ons
     * under Edit Active Subscriptions.
     */
    public function cancel(Workspace $workspace, int $id, int $changeId, User $user): CustomerSubscription
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        [$subscription, $change] = DB::transaction(function () use ($workspace, $id, $changeId, $user) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $change       = $this->changes->lockOf($subscription, $changeId) ?? abort(404, 'Change not found.');

            if (! $this->access->allows($user, $workspace, match (true) {
                $change->isPlanChange()  => self::CHANGE_PLAN,
                $change->isPriceChange() => self::PRICING,
                default                  => self::EDIT,
            })) {
                abort(403, 'Your role does not allow this.');
            }

            if (! $change->isScheduled()) {
                $this->refuse("Change {$change->number} is not waiting for its ".($change->movesPlan() ? 'day' : 'renewal').': it '.CustomerSubscriptionPriceChanges::ended($change).' already.');
            }

            return [$subscription, $this->changes->update($change, ['status' => Change::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $user->id])];
        });

        $what = match (true) {
            $change->isPlanChange()  => "plan change {$change->number} (to {$change->toPlan?->name})",
            // Phase E4a.
            $change->isPriceChange() => "price change {$change->number} (to version {$change->to_plan_version} of {$change->toPlan?->name})",
            default                  => "change {$change->number}",
        };

        ActivityLogService::record('updated', "Cancelled {$what} of subscription {$subscription->number}, which was to take effect on {$this->day($workspace, $change->effective_on->toDateString())}", $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /**
     * Inside a transaction holding $subscription, before its period $at is
     * invoiced: its change scheduled for that period's start applied - once
     * its day has come, or when the period is invoiced ahead ($now). Phase
     * E3a: a plan change whose day came within an earlier period is made from
     * that day instead, its days prorated (CustomerSubscriptionPlanChanges).
     * Phase E3b: true when it began its billing again - a plan billed
     * otherwise: its next period is then worked out afresh. Phase E4a: a price
     * change its customer has not accepted by then lapses instead - the period
     * billed at its price.
     */
    public function applyDue(Workspace $workspace, CustomerSubscription $subscription, array $at, string $today, bool $now): bool
    {
        $change = $this->changes->scheduledOf($subscription);
        $on     = $change?->effective_on->toDateString();

        if ($change === null || $on > $at['starts_on'] || (! $now && $on > $today) || ($change->isPlanChange() && $on < $at['starts_on'])) {
            return false;
        }

        if ($change->awaitsAnswer()) {
            $this->changes->update($change, ['status' => Change::LAPSED]);

            ActivityLogService::record('updated', "The new price of subscription {$subscription->number} (price change {$change->number}) lapsed: its customer had not accepted it by {$this->day($workspace, $on)}", $subscription, ['source' => $now ? 'api' : 'system']);

            return false;
        }

        $this->apply($subscription, $change);
        $this->changes->update($change, ['status' => Change::APPLIED, 'applied_at' => now()]);

        $money = fn ($amount) => "{$subscription->currency} ".number_format((float) $amount, 2);

        ActivityLogService::record('updated', match (true) {
            $change->isPlanChange()  => "Moved subscription {$subscription->number} to {$change->toPlan?->name} (change {$change->number}) as its period began on {$this->day($workspace, $on)}",
            $change->isPriceChange() => "Moved subscription {$subscription->number} to the prices of {$change->toPlan?->name} version {$change->to_plan_version} (price change {$change->number}) as its period began on {$this->day($workspace, $on)}: {$money($change->from_amount)} to {$money($change->to_amount)} each period",
            default                  => "Made change {$change->number} of subscription {$subscription->number} as its period began on {$this->day($workspace, $on)}",
        }, $subscription, ['source' => $now ? 'api' : 'system']);

        return $change->billedOtherwise();
    }

    /**
     * Its lines as $change says - each its id kept, an add-on taken made, one
     * let go removed - and what it then bills each period. Phase E3a: a plan
     * change moves it to the plan and version it takes - and that version's
     * proration, as a new subscription takes its plan's - keeps on the change
     * whether it then bills more or less, and is kept in its history, made by
     * $user (none: the schedule). Phase E4a: a price change, to its plan's
     * current version, alike.
     */
    public function apply(CustomerSubscription $subscription, Change $change, ?User $user = null): void
    {
        $kept        = $subscription->lines->concat($subscription->addons)->keyBy('id');
        $lines       = $change->lines;
        $adjustments = $change->adjustments ?? [];
        [$before]    = $this->quotes->totals($subscription);

        foreach ($lines as $at => $row) {
            $line = $row['line_id'] !== null ? $kept->get($row['line_id']) : null;

            if ($row['from'] === null) {
                $lines[$at]['line_id'] = $this->subscriptions->addLine($subscription, $row['make'])->id;

                foreach ($adjustments as $index => $adjustment) {
                    if (($adjustment['row'] ?? null) === $at) {
                        $adjustments[$index]['line_id'] = $lines[$at]['line_id'];
                    }
                }
            } elseif ($line !== null && $row['to'] === null) {
                $this->subscriptions->removeLine($line);
            } elseif ($line !== null) {
                $this->subscriptions->updateLine($line, ['quantity' => $row['to'], 'amount' => $row['to_amount']]);
            }
        }

        $this->subscriptions->forgetLines($subscription);
        $this->changes->update($change, ['lines' => $lines, 'adjustments' => $adjustments]);

        [$amount, $discount] = $this->quotes->totals($subscription);

        if (! $change->movesPlan()) {
            $this->subscriptions->update($subscription, ['amount' => $amount, 'discount_amount' => $discount]);

            return;
        }

        $version = $this->plans->findVersion($change->toPlan, $change->to_plan_version);

        $this->subscriptions->update($subscription, [
            'amount'           => $amount,
            'discount_amount'  => $discount,
            'customer_plan_id' => $change->to_plan_id,
            'plan_version'     => $change->to_plan_version,
            'proration'        => $version?->snapshot['proration'] ?? CustomerPlan::PRORATE_NONE,
            ...($user ? ['updated_by' => $user->id] : []),
        ]);
        $this->subscriptions->forgetPlan($subscription);

        // Phase E3b: to a plan billed otherwise, its billing begun again.
        if ($change->billedOtherwise()) {
            $this->beginAgain($subscription, $change, $version?->snapshot ?? []);
        }

        $this->changes->update($change, ['from_amount' => $before, 'to_amount' => $amount, 'direction' => CustomerSubscriptionPlanChangeQuote::direction($before, $amount, $change->billing('from'), $change->billing('to'))]);
        $this->events->record($subscription, $change->isPriceChange() ? CustomerSubscriptionEvent::PRICE_CHANGED : CustomerSubscriptionEvent::PLAN_CHANGED, null, $change->effective_on->toDateString(), $change->isPriceChange() ? $this->priceWords($subscription, $change) : $this->planWords($change), $user);
    }

    /**
     * Phase E3b: moved to a plan billed at another interval or timing, from
     * the day $change takes effect: its interval and timing the new plan's -
     * once a period of it is billed, its billing begun again that day, kept
     * on the change (worked out on its schedule before the move) - and its
     * next invoice worked out afresh. Phase E4b: a new term begins with it,
     * as the version it takes ($snapshot) has its term and renewal.
     */
    private function beginAgain(CustomerSubscription $subscription, Change $change, array $snapshot): void
    {
        $on = $change->effective_on->toDateString();
        $n  = $this->reckon->beginsAgain($subscription, $on);

        $this->subscriptions->update($subscription, [
            'interval_count' => $change->to_interval_count, 'interval_unit' => $change->to_interval_unit, 'timing' => $change->to_timing,
            // Phase E4b: the new plan's term and renewal - a new term from the period its billing begins again with; nothing billed yet, its first.
            'term_periods'   => $snapshot['term_periods'] ?? null,
            'renewal'        => $snapshot['renewal'] ?? CustomerPlan::RENEWAL_AUTOMATIC,
            'renewal_price'  => $snapshot['renewal_price'] ?? CustomerPlan::RENEWAL_PRICE_KEEP,
            'term_number'    => $n === null ? $subscription->term_number : $subscription->term_number + 1,
            'term_sequence'  => $n ?? $subscription->term_sequence,
            'renews_on'      => null,
            'renewed_term'   => null, 'renewed_by' => null, 'renewed_at' => null, 'renewal_confirmation' => null,
        ]);

        if ($n !== null) {
            $this->changes->update($change, ['anchor_on' => $on, 'anchor_sequence' => $n]);
        }

        $this->subscriptions->loadPlanAnchors($subscription);

        if ($subscription->next_invoice_date !== null) {
            $this->subscriptions->update($subscription, ['next_invoice_date' => $this->reckon->next($subscription)['bill_on']]);
        }
    }

    /**
     * Phase E3b: its next period invoiced at once, as the schedule invoices
     * one - the first of a plan billed otherwise, begun today - in a
     * transaction of its own inside the one holding it. None, with why, when
     * it cannot be made: nothing of it is kept.
     *
     * @return array{0: ?CustomerSubscriptionPeriod, 1: ?string}
     */
    public function invoiceNext(Workspace $workspace, CustomerSubscription $subscription, string $today, ?User $user): array
    {
        try {
            return [DB::transaction(function () use ($workspace, $subscription, $today, $user) {
                $at     = $this->reckon->next($subscription);
                $draft  = $this->reckon->asDraft($workspace, $subscription, false);
                $period = $this->reckon->begin($subscription, $at, $today, false, $user);
                $period = $this->reckon->finish($subscription, $period, $this->invoicing->make($workspace, $subscription, $period, $today, ! $draft, $user), $draft);

                $this->subscriptions->update($subscription, ['next_invoice_date' => $this->reckon->billOnAfter($subscription, $at['sequence'])]);

                return $period;
            }), null];
        } catch (SubscriptionInvoiceRefused $e) {
            return [null, $e->getMessage()];
        }
    }

    /**
     * Its charges on an invoice of their own, made now as its invoices are -
     * "SUB-00001/Change 1" - for the days to $until, in a transaction of its
     * own inside the one holding it. None, with why, when it cannot be made:
     * nothing of it is kept, and its charges wait for its next invoice.
     *
     * @return array{0: ?CustomerSubscriptionPeriod, 1: ?string}
     */
    public function invoiceCharges(Workspace $workspace, CustomerSubscription $subscription, Change $change, string $until, string $today, ?User $user): array
    {
        try {
            return [DB::transaction(function () use ($workspace, $subscription, $change, $until, $today, $user) {
                $period = $this->periods->saveChange($subscription, [
                    'starts_on'   => $today,
                    'ends_on'     => $until,
                    'bill_on'     => $today,
                    'status'      => CustomerSubscriptionPeriod::INVOICED,
                    'invoiced_on' => $today,
                    'late'        => false,
                    'attempts'    => 1,
                    'made_by'     => $user?->id,
                ]);
                $this->changes->update($change, ['billed_period_id' => $period->id]);

                $draft = $subscription->invoice_method === CustomerSubscription::INVOICE_DRAFT;

                return $this->reckon->finish($subscription, $period, $this->invoicing->make($workspace, $subscription, $period, $today, ! $draft, $user), $draft);
            }), null];
        } catch (SubscriptionInvoiceRefused $e) {
            // Its own transaction undone: nothing of it is billed.
            $this->changes->update($change, ['billed_period_id' => null]);

            return [null, $e->getMessage()];
        }
    }

    /**
     * Refused unless it is active or in its trial, with no change waiting for
     * its day - (Phase E3a) a plan change's too.
     */
    public function check(Workspace $workspace, CustomerSubscription $subscription): void
    {
        if ($subscription->status !== CustomerSubscription::ACTIVE && ! $subscription->isTrialing()) {
            $this->refuse(match (true) {
                $subscription->isDraft()      => "{$subscription->number} is a draft: change it in its form.",
                // Phase E1.
                $subscription->isCancelling() => "{$subscription->number} is to be cancelled on {$this->day($workspace, $subscription->cancels_on->toDateString())}: keep it first, to change it.",
                // Phase E2a.
                $subscription->isPaused()     => "{$subscription->number} is paused: resume it first, to change it.",
                default                       => "{$subscription->number} has ended: it is kept as it was.",
            });
        }

        $waiting = $this->changes->scheduledOf($subscription);

        if ($waiting !== null) {
            $this->refuse("{$subscription->number} has ".match (true) {
                $waiting->isPlanChange()  => 'plan change',
                $waiting->isPriceChange() => 'price change',
                default                   => 'change',
            }." {$waiting->number} waiting for {$this->day($workspace, $waiting->effective_on->toDateString())}: cancel it first, to make another.");
        }
    }

    /** Its credits on a credit note of the period's invoice, issued at once. */
    private function credit(Workspace $workspace, CustomerSubscription $subscription, Change $change, array $quote, string $today, User $user): void
    {
        $invoice = $quote['credit']['invoice'];
        $note    = $this->creditNotes->create($workspace, $invoice->id, $user, [
            'document_date'  => max($today, (string) $invoice->document_date),
            'reason'         => "Subscription {$subscription->number}, change {$change->number}: {$this->what($change)}.",
            'internal_notes' => "Made by Subscriptions for {$subscription->number}'s change {$change->number}, prorated for {$change->days} of {$change->of_days} days.",
            'lines'          => $quote['credit']['lines'],
        ]);

        $this->changes->update($change, ['credit_note_id' => $this->creditNotes->issue($workspace, $note->id, $user)->id]);
    }

    /** "Changed subscription SUB-00001 (change 1): Cloud Seat 8 to 12 - USD 21.94 charged at once." */
    private function described(Workspace $workspace, CustomerSubscription $subscription, Change $change): string
    {
        $money = fn ($amount) => "{$subscription->currency} ".number_format((float) $amount, 2);

        if ($change->isScheduled()) {
            return "Scheduled change {$change->number} of subscription {$subscription->number} for {$this->day($workspace, $change->effective_on->toDateString())}: {$this->what($change)}";
        }

        $billed = array_filter([
            (float) $change->charge_amount > 0 ? $money($change->charge_amount).($change->billed_period_id ? ' charged at once' : ' to its next invoice') : null,
            (float) $change->credit_amount > 0 ? $money($change->credit_amount).' credited' : null,
        ]);

        return "Changed subscription {$subscription->number} (change {$change->number}): {$this->what($change)}".($billed ? ' - '.implode(', ', $billed) : '');
    }

    /** "Cloud Seat 8 to 12, Priority Support taken". */
    private function what(Change $change): string
    {
        $plain = fn (string $number) => str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;

        return implode(', ', array_map(fn (array $line) => match (true) {
            $line['from'] === null => "{$line['name']} taken",
            $line['to'] === null   => "{$line['name']} let go",
            default                => "{$line['name']} {$plain($line['from'])} to {$plain($line['to'])}",
        }, $change->lines));
    }

    /** Phase E3a: "Starter to Growth, an upgrade: more seats" - a plan change as its history says it. Phase E3b: "…, billed yearly in advance: …". */
    private function planWords(Change $change): string
    {
        $direction = [Change::UPGRADE => 'an upgrade', Change::DOWNGRADE => 'a downgrade'][$change->direction] ?? 'billing the same';
        $billed    = $change->billedOtherwise() ? ', billed '.CustomerPlan::billedLabel((int) $change->to_interval_count, $change->to_interval_unit, $change->to_timing) : '';

        return "{$change->fromPlan?->name} to {$change->toPlan?->name}, {$direction}{$billed}".($change->note ? ": {$change->note}" : '');
    }

    /** Phase E4a: "Starter version 1 to version 3: USD 180.00 to USD 200.00 each period" - a price change as its history says it. */
    private function priceWords(CustomerSubscription $subscription, Change $change): string
    {
        $money = fn ($amount) => "{$subscription->currency} ".number_format((float) $amount, 2);

        return "{$change->toPlan?->name} version {$change->from_plan_version} to version {$change->to_plan_version}: {$money($change->from_amount)} to {$money($change->to_amount)} each period".($change->note ? ": {$change->note}" : '');
    }

    private function today(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->toDateString();
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
