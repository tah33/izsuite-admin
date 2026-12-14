<?php

namespace App\Services\Api\Subscriptions;

use App\Exceptions\SubscriptionInvoiceRefused;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\CustomerSubscriptionSetting;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Services\Api\Sales\DocumentEmailService;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * A subscription's billing periods as the schedule reckons and keeps them
 * (Doc 20 Phases C1 and C2), whether invoiced one by one
 * (CustomerSubscriptionBilling) or combined (CustomerSubscriptionCombining):
 *
 * - which comes next - the one after the last invoiced, a failed one again -
 *   with its days and billing day, and the day the one after it is billed;
 * - whether it was missed: its day passed after its subscription was
 *   activated - one due before is billed as it is activated, not missed;
 * - whether its invoice is a draft: as its subscription says, or a missed
 *   one's as the catch-up rule says;
 * - kept as it is invoiced, then with its invoice - Nothing to Bill when no
 *   line of the invoice bills it;
 * - a failure kept on it, with why, outside the transaction that failed;
 * - once its transaction is over, its invoice e-mailed where its
 *   subscription says so - once, however many periods it bills - and told
 *   in the Activity Log.
 *
 * Phase D2a: where its partial days are invoiced on their own
 * (CustomerSubscriptionProration), they come first, on their first day - a
 * row of their own, kind partial - then its first period.
 *
 * Phase E2a: a period that begins inside a pause whose billing was stopped
 * is kept as not billed (Paused), so its schedule goes on after it. Phase
 * E2b: while a pause extends its term, its periods from it wait (held), and
 * its days are worked out as the pause re-anchored them once it resumed.
 *
 * Phase E4b: a subscription's term is so many of its billing periods - from
 * the first of its current term - and nothing after a term that is not
 * renewed is billed.
 *
 * Phase F2: a billing period is kept with its metered lines as it is
 * invoiced (usage_lines) - what its own days' usage is billed by; the days
 * whose usage its invoice bills are fixed as it is made
 * (CustomerUsageInvoicing). An ended subscription's last usage is a row of
 * its own (kind usage), kept the same way.
 */
class CustomerSubscriptionPeriods
{
    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerSubscriptionSettingRepository $settings,
        protected CustomerSubscriptionSchedule $schedule,
        protected CustomerSubscriptionInvoicing $invoicing,
        protected DocumentEmailService $emails,
        protected BusinessCalendar $calendar,
        protected CustomerSubscriptionProration $proration,
        protected CustomerUsagePeriods $usage,
    ) {}

    /**
     * $subscription's next period: the one after its last invoiced - its
     * failed one tried again - from 0. Phase D2a: its partial days first,
     * where they are invoiced on their own.
     *
     * @return array{kind: string, sequence: ?int, starts_on: string, ends_on: string, bill_on: string}
     */
    public function next(CustomerSubscription $subscription): array
    {
        if ($this->proration->billsAlone($subscription)) {
            $partial = $this->periods->partialOf($subscription);

            if ($partial === null || $partial->status === CustomerSubscriptionPeriod::FAILED) {
                $days = $this->proration->partial($subscription);

                return ['kind' => CustomerSubscriptionPeriod::PARTIAL, 'sequence' => null, 'starts_on' => $days['starts_on'], 'ends_on' => $days['ends_on'], 'bill_on' => $days['starts_on']];
            }
        }

        $last = $this->periods->latestOf($subscription);

        return $this->at($subscription, match (true) {
            $last === null                                       => 0,
            $last->status === CustomerSubscriptionPeriod::FAILED => $last->sequence,
            default                                              => $last->sequence + 1,
        });
    }

    /**
     * Period $sequence's days and billing day - in advance its first day, in
     * arrears the day after its last. Phase E2b: as its billing is
     * re-anchored by a pause that extended its term (its anchors).
     *
     * @return array{kind: string, sequence: int, starts_on: string, ends_on: string, bill_on: string}
     */
    public function at(CustomerSubscription $subscription, int $sequence): array
    {
        [$start, $end] = $this->schedule->period($subscription, $sequence);

        return [
            'kind'      => CustomerSubscriptionPeriod::PERIOD,
            'sequence'  => $sequence,
            'starts_on' => $start->toDateString(),
            'ends_on'   => $end->toDateString(),
            // Phase E3b: as its stretch of the schedule is billed - a plan billed otherwise may have moved it.
            'bill_on'   => ($this->schedule->timingOf($subscription, $sequence) === CustomerPlan::IN_ARREARS ? $end->addDay() : $start)->toDateString(),
        ];
    }

    /**
     * Phase E3b: the period a plan change billed otherwise begins its billing
     * again with, taking effect on $on - the one beginning that day, while it
     * is not invoiced; else the one after the period $on falls in, which then
     * ends the day before. None while nothing of it is billed as a period -
     * in its trial, or before its first period: its schedule simply becomes
     * the new plan's, from its anchor.
     */
    public function beginsAgain(CustomerSubscription $subscription, string $on): ?int
    {
        if ($subscription->isTrialing() || $on < $subscription->anchor_date->toDateString()) {
            return null;
        }

        [$n, $start] = $this->schedule->periodAt($subscription, $on);
        $row         = $this->periods->findBySequence($subscription, $n);

        return $start->toDateString() === $on && ($row === null || $row->status === CustomerSubscriptionPeriod::FAILED) ? $n : $n + 1;
    }

    /** The day the period after $sequence is billed: $subscription's next invoice, once $sequence is billed - its first period's after its partial days (none). */
    public function billOnAfter(CustomerSubscription $subscription, ?int $sequence): string
    {
        return $this->at($subscription, $sequence === null ? 0 : $sequence + 1)['bill_on'];
    }

    /**
     * Phase E4b: $subscription's current term - its first and last days, and
     * the day the next would begin - as its billing periods fall: a pause
     * that extended its term, or a plan billed otherwise, moved them. None:
     * it has no term.
     *
     * @return array{starts_on: string, ends_on: string, renews_on: string}|null
     */
    public function term(CustomerSubscription $subscription): ?array
    {
        return $this->schedule->term($subscription);
    }

    /** Phase E4b: whether billing period $at comes after the term of $subscription, which is not renewed - never billed. */
    public function endedBy(CustomerSubscription $subscription, array $at): bool
    {
        return $at['kind'] === CustomerSubscriptionPeriod::PERIOD
            && $subscription->hasTerm()
            && ! $subscription->renews()
            && $at['sequence'] >= $subscription->term_sequence + $subscription->term_periods;
    }

    /** Phase E1: whether $at begins on or after the day $subscription is cancelled - never billed. */
    public function cancelledBy(CustomerSubscription $subscription, array $at): bool
    {
        return $subscription->cancels_on !== null && $at['starts_on'] >= $subscription->cancels_on->toDateString();
    }

    /**
     * Phase E2a: whether billing period $at begins inside a pause of
     * $subscription's whose billing was stopped - from its first day to the
     * day before it resumed, or while it lasts - and so is never billed. Its
     * stoppedPauses are read with it (lockForBilling(), billingOf()).
     */
    public function pausedFor(CustomerSubscription $subscription, array $at): bool
    {
        return $at['kind'] === CustomerSubscriptionPeriod::PERIOD
            && $subscription->stoppedPauses->contains(fn (CustomerSubscriptionPause $pause) => $pause->covers($at['starts_on']));
    }

    /**
     * Phase E2b: whether billing period $at waits for $subscription to
     * resume - paused, its term extended - its days moved on by the days it
     * is paused as it resumes: in advance, one beginning on or after the day
     * it was paused; in arrears, one not over by then. Those before are
     * billed as before.
     */
    public function heldFor(CustomerSubscription $subscription, array $at): bool
    {
        $pause = $subscription->isPaused() ? $subscription->pause : null;

        if ($pause === null || ! $pause->extendsTerm()) {
            return false;
        }

        return ($subscription->timing === CustomerPlan::IN_ARREARS ? $at['ends_on'] : $at['starts_on']) >= $pause->paused_on->toDateString();
    }

    /** Phase E2a: period $at kept as not billed - it began while its subscription was paused, its billing stopped. */
    public function skip(CustomerSubscription $subscription, array $at, ?User $user): CustomerSubscriptionPeriod
    {
        return $this->periods->save($subscription, $at, [
            ...$at,
            'status'            => CustomerSubscriptionPeriod::PAUSED,
            'sales_document_id' => null,
            'invoiced_on'       => null,
            'late'              => false,
            'sent_as'           => null,
            'note'              => "Not billed: it began while {$subscription->number} was paused, its billing stopped.",
            'made_by'           => $user?->id,
        ]);
    }

    /** Whether period $at was missed: its day passed, after its subscription was activated. */
    public function late(Workspace $workspace, CustomerSubscription $subscription, array $at, string $today): bool
    {
        return $at['bill_on'] < $today && $at['bill_on'] >= $this->activatedOn($workspace, $subscription);
    }

    /** Whether its invoice is a draft for review: as its subscription says, or - missed - as the catch-up rule says. */
    public function asDraft(Workspace $workspace, CustomerSubscription $subscription, bool $late): bool
    {
        return $subscription->invoice_method === CustomerSubscription::INVOICE_DRAFT
            || ($late && $this->settings->forWorkspace($workspace)->missed_invoices === CustomerSubscriptionSetting::MISSED_DRAFT);
    }

    /** Period $at of $subscription kept as it is invoiced, inside the transaction holding the subscription: its invoice comes next. */
    public function begin(CustomerSubscription $subscription, array $at, string $today, bool $late, ?User $user): CustomerSubscriptionPeriod
    {
        $kept = $this->periods->findAt($subscription, $at);

        return $this->periods->save($subscription, $at, [
            ...$at,
            'status'            => CustomerSubscriptionPeriod::INVOICED,
            'sales_document_id' => null,
            'invoiced_on'       => $today,
            'late'              => $late,
            'sent_as'           => null,
            'note'              => null,
            'attempts'          => ($kept?->attempts ?? 0) + 1,
            'made_by'           => $user?->id,
            // Phase F2: its usage's days, fixed the first time its invoice is made, kept as it is invoiced again; a billing period's metered lines as they are now.
            'usage_from'        => $kept?->usage_from?->toDateString(),
            'usage_until'       => $kept?->usage_until?->toDateString(),
            'usage_lines'       => $at['kind'] === CustomerSubscriptionPeriod::PERIOD ? $this->usage->linesNow($subscription) : null,
        ]);
    }

    /** $period kept with its invoice - a draft, or issued - or, $invoice none, as Nothing to Bill. */
    public function finish(CustomerSubscription $subscription, CustomerSubscriptionPeriod $period, ?SalesDocument $invoice, bool $draft): CustomerSubscriptionPeriod
    {
        return $this->periods->update($period, $invoice
            ? [
                'sales_document_id' => $invoice->id,
                'sent_as'           => $draft ? CustomerSubscriptionPeriod::SENT_DRAFT : CustomerSubscriptionPeriod::SENT_ISSUED,
                'note'              => $draft && $period->late && $subscription->invoice_method !== CustomerSubscription::INVOICE_DRAFT ? 'Made as a draft for review: its day was missed.' : null,
            ]
            : ['status' => CustomerSubscriptionPeriod::NOTHING, 'note' => match (true) {
                $period->isPartial() => 'Nothing to bill: its lines are billed by their usage, or come to nothing for these days.',
                // Phase F2: an ended subscription's last usage, all of it within what it includes.
                $period->isUsage()   => 'Nothing to bill: its usage is within what it includes.',
                default              => 'Nothing to bill: its lines are billed by their usage.',
            }]);
    }

    /**
     * Period $at kept as failed, with why - outside the transaction that
     * failed, which kept nothing - and in the Activity Log the first time,
     * or when why changes. One made meanwhile is left as it is. $reported:
     * the error is reported already - a combined invoice's, once for all.
     */
    public function failed(Workspace $workspace, int $subscriptionId, array $at, Throwable $e, ?User $user, bool $reported = false): ?CustomerSubscriptionPeriod
    {
        if (! $reported && ! $e instanceof SubscriptionInvoiceRefused) {
            report($e);
        }

        return DB::transaction(function () use ($workspace, $subscriptionId, $at, $e, $user) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $subscriptionId);
            $kept         = $this->periods->findAt($subscription, $at);

            if ($kept && $kept->status !== CustomerSubscriptionPeriod::FAILED) {
                return $kept;
            }

            $why    = Str::limit($e instanceof SubscriptionInvoiceRefused ? $e->getMessage() : 'Something went wrong making its invoice. It is tried again on the schedule\'s next run.', 497);
            $period = $this->periods->save($subscription, $at, [
                ...$at,
                'status'            => CustomerSubscriptionPeriod::FAILED,
                'sales_document_id' => null,
                'invoiced_on'       => null,
                'late'              => $this->late($workspace, $subscription, $at, $this->calendar->today($workspace)->toDateString()),
                'sent_as'           => null,
                'note'              => $why,
                'attempts'          => ($kept?->attempts ?? 0) + 1,
                'made_by'           => $user?->id,
            ]);

            if ($kept?->note !== $why) {
                ActivityLogService::record('updated', "Could not make the invoice for subscription {$this->invoicing->reference($subscription, $period)}: {$why}", $subscription, ['source' => $user ? 'api' : 'system']);
            }

            return $period;
        });
    }

    /**
     * Once their transaction is over: $periods' invoice - one, however many
     * periods it bills - e-mailed to its customer where their subscription
     * says so (each period's note saying why not, when the customer has no
     * address), and in the Activity Log. $again: how a period invoiced again
     * is told.
     *
     * @param  non-empty-list<CustomerSubscriptionPeriod>  $periods  one invoice's - or one period with nothing to bill
     * @return non-empty-list<CustomerSubscriptionPeriod>
     */
    public function sent(Workspace $workspace, array $periods, ?string $again): array
    {
        $first        = $periods[0];
        $subscription = $first->subscription;
        $invoice      = $first->invoice;
        $emailed      = null;

        // Phase E2a: a period begun while its billing was stopped - nothing to send.
        if ($first->status === CustomerSubscriptionPeriod::PAUSED) {
            ActivityLogService::record('updated', "Not billed: subscription {$this->invoicing->reference($subscription, $first)} ({$this->invoicing->days($workspace, $first)}) began while it was paused, its billing stopped", $subscription, ['source' => $first->made_by ? 'api' : 'system']);

            return $periods;
        }

        if ($invoice && $first->sent_as === CustomerSubscriptionPeriod::SENT_ISSUED && $subscription->invoice_method === CustomerSubscription::INVOICE_ISSUE_EMAIL) {
            $queued = true;

            try {
                $emailed = $this->emails->sendAutomatically($workspace, $invoice);
            } catch (Throwable $e) {
                report($e);
                $queued = false;
            }

            $periods = array_map(fn (CustomerSubscriptionPeriod $period) => $this->periods->update($period, $emailed
                ? ['sent_as' => CustomerSubscriptionPeriod::SENT_EMAILED]
                : ['note' => $queued ? "Issued, not e-mailed: {$subscription->contact?->name} has no e-mail address." : 'Issued, but its e-mail could not be queued: e-mail it from its page in Sales.']), $periods);
        }

        $what  = implode(' and ', array_map(fn (CustomerSubscriptionPeriod $period) => "{$this->invoicing->reference($period->subscription, $period)} ({$this->invoicing->days($workspace, $period)})", $periods));
        $whose = (count($periods) > 1 ? 'subscriptions ' : 'subscription ').$what;

        ActivityLogService::record($invoice ? 'created' : 'updated', match (true) {
            $invoice === null   => "Nothing to bill for {$whose}: ".($first->isUsage() ? 'its usage is within what it includes' : 'its lines are billed by their usage'),
            $invoice->isDraft() => ($again ? "{$again}: m" : 'M')."ade a draft invoice for {$whose}, for review",
            default             => ($again ? "{$again}: i" : 'I')."ssued invoice {$invoice->number} for {$whose}".($emailed ? " and e-mailed it to {$emailed}" : ''),
        }.($first->late ? (count($periods) > 1 ? ' - their day was missed' : ' - its day was missed') : ''), $invoice ?? $subscription, ['source' => $first->made_by ? 'api' : 'system']);

        return $periods;
    }

    /** The business's day $subscription was activated. */
    private function activatedOn(Workspace $workspace, CustomerSubscription $subscription): string
    {
        return $subscription->activated_at?->setTimezone($this->calendar->timezone($workspace))->toDateString() ?? '';
    }
}
