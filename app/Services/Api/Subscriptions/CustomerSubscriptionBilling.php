<?php

namespace App\Services\Api\Subscriptions;

use App\Enums\SalesDocumentStatus;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionChangeRepository;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Repositories\User\WorkspaceRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\Features;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\BusinessStatus;
use App\Support\FeatureCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Recurring invoices made on schedule (Doc 20 sections 20.12 to 20.14 -
 * Phases C1 and C2). Hourly, each business is seen by its own today: each
 * active subscription whose next invoice is due has its billing periods
 * invoiced in turn, as many as have come - a period missed (its day passed
 * while the schedule could not run, the app was off or the business shut) is
 * made as Settings → Customer Subscriptions' catch-up rule says, and marked
 * late (CustomerSubscriptionPeriods reckons and keeps them).
 *
 * - One period, one row, unique by its subscription and number: run again,
 *   or retried, the schedule never makes a second invoice for it (20.39).
 * - Each is made in one transaction holding its subscription, so the
 *   schedule and someone invoicing it by hand never bill it at once, and
 *   one that fails keeps nothing but the period's note of why (20.13): it
 *   is tried again on the next run.
 * - Phase C2: while Settings → Customer Subscriptions combines invoices, a
 *   customer's subscriptions due the same day, alike in all one invoice
 *   holds, are billed on one first (CustomerSubscriptionCombining); the rest
 *   one by one.
 * - Made as its subscription says - a draft for review, issued, or issued
 *   and e-mailed to its customer (the e-mail queued once it is issued) - by
 *   the schedule (System in the Activity Log) or, under Generate Invoices,
 *   by hand, always on an invoice of its own: the next period now, whatever
 *   its day, or a period again whose draft was deleted or whose invoice was
 *   voided.
 * - Nothing is made while Subscriptions is off, or the business is shut or
 *   read-only (20.38); its periods are made, late, once it is not.
 * - Phase D2b: a change scheduled for a period's start is made just before
 *   that period is invoiced - on its day, or as the period is invoiced ahead -
 *   and on its day even with nothing due (CustomerSubscriptionChanges).
 * - Phase E1: one whose cancellation is scheduled is billed until its day,
 *   nothing from it; after the invoices, each whose day has come is
 *   cancelled (CustomerSubscriptionCancellation).
 * - Phase E2a: one paused is billed as before while its billing continues;
 *   while it is stopped, each period that begins in its pause is kept as not
 *   billed on its day - a period begun before it is billed as before. Before
 *   the invoices, each whose day to resume has come is resumed
 *   (CustomerSubscriptionPausing), and billed from it. Phase E2b: while its
 *   term is extended, nothing from its pause is billed - its days move on by
 *   the days paused as it resumes.
 * - Phase D1: first each business's trials ended are made active or expired,
 *   and those ending soon told so (CustomerSubscriptionTrials) - a trial made
 *   active is billed in the same run. A trial is never invoiced.
 * - Phase E3a: before the invoices, each plan change whose day has come is
 *   made (CustomerSubscriptionPlanChanges) - once its periods before that day
 *   are invoiced - and its subscription billed on its new plan from then; one
 *   kept waiting so is made from its day as a later period is invoiced. A
 *   period after a plan change's day still to come is not invoiced ahead.
 * - Phase E4b: after the cancellations, each whose term has ended is renewed
 *   or expires, and those renewing soon are reminded
 *   (CustomerSubscriptionRenewals). Nothing after a term that is not renewed
 *   is billed.
 */
class CustomerSubscriptionBilling
{
    use RefusesConflicts;

    public const GENERATE = 'subscriptions.invoices.generate';

    /** At most this many of one subscription's periods a run: a long-missed daily plan catches up over several. */
    public const MOST_A_RUN = 31;

    /** Phase E2a: at most this many periods begun while it was paused passed over by Invoice Now, before its next. */
    private const MOST_PASSED = 400;

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerSubscriptionSettingRepository $settings,
        protected WorkspaceRepository $workspaces,
        protected CustomerSubscriptionPeriods $reckon,
        protected CustomerSubscriptionCombining $combining,
        protected CustomerSubscriptionInvoicing $invoicing,
        protected CustomerSubscriptionTrials $trials,
        protected CustomerSubscriptionChanges $changes,
        protected CustomerSubscriptionChangeRepository $changeRows,
        protected CustomerSubscriptionCancellation $cancellations,
        protected CustomerSubscriptionPausing $pausing,
        protected CustomerSubscriptionPlanChanges $planChanges,
        protected CustomerSubscriptionPriceChanges $priceChanges,
        protected CustomerSubscriptionRenewals $renewals,
        protected CustomerSubscriptionLastUsage $lastUsage,
        protected CustomerSubscriptionDunning $dunning,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /** The schedule's run: every business's due periods invoiced. Returns how many periods it billed. */
    public function run(): int
    {
        $billed = 0;

        // The furthest-ahead today any business has: its own timezone decides which are due - and a trial is told it ends up to a month ahead.
        $ahead = now()->addDay();
        $ids   = array_unique([
            ...$this->subscriptions->billableWorkspaceIds($ahead->toDateString()), ...$this->subscriptions->trialWorkspaceIds($ahead->copy()->addDays(31)->toDateString()),
            ...$this->changeRows->dueWorkspaceIds($ahead->toDateString()), ...$this->subscriptions->cancellationWorkspaceIds($ahead->toDateString()),
            ...$this->subscriptions->resumeWorkspaceIds($ahead->toDateString()),
            // Phase E4b: a renewal coming - its customer reminded up to a year ahead.
            ...$this->subscriptions->renewalWorkspaceIds($ahead->copy()->addDays(CustomerSubscriptionRenewals::MOST_NOTICE_DAYS)->toDateString()),
            // Phase F2: an ended subscription's last usage to invoice.
            ...$this->subscriptions->lastUsageWorkspaceIds(),
            // Phase G2a: an invoice of a running subscription overdue, or one Past Due.
            ...$this->dunning->workspaceIds($ahead->toDateString()),
        ]);
        sort($ids);

        foreach ($ids as $id) {
            $workspace = $this->workspaces->find($id);

            if (! $workspace || ! $this->bills($workspace)) {
                continue;
            }

            $today  = $this->today($workspace);
            $failed = [];

            // Phase D1: trials ended first - one made active is billed below.
            try {
                $this->trials->run($workspace, $today);
            } catch (Throwable $e) {
                report($e);
            }

            // Phase E2a: those whose day to resume has come resumed - billed below from it.
            try {
                $this->pausing->run($workspace, $today);
            } catch (Throwable $e) {
                report($e);
            }

            // Phase E3a: plan changes whose day has come made - billed below on their new plan.
            try {
                $this->planChanges->run($workspace, $today);
            } catch (Throwable $e) {
                report($e);
            }

            // Combined first, where they may be; a combined invoice that failed is tried again on the next run, combined.
            if ($this->settings->forWorkspace($workspace)->consolidate_invoices) {
                try {
                    ['billed' => $together, 'failed' => $failed] = $this->combining->run($workspace, $today);
                    $billed += $together;
                } catch (Throwable $e) {
                    report($e);
                }
            }

            // Phase D2b: those with a change due too - made on its day, though nothing is invoiced.
            foreach (array_values(array_unique([...$this->subscriptions->dueIn($workspace, $today), ...$this->changeRows->dueSubscriptionIds($workspace, $today)])) as $subscriptionId) {
                if (in_array($subscriptionId, $failed, true)) {
                    continue;
                }

                // One subscription's trouble - a failed invoice is kept on its period - never stops the others'.
                try {
                    $billed += $this->catchUp($workspace, $subscriptionId, $today);
                } catch (Throwable $e) {
                    report($e);
                }
            }

            // Phase E1: those whose cancellation day has come, cancelled - their periods before it invoiced above.
            try {
                $this->cancellations->run($workspace, $today);
            } catch (Throwable $e) {
                report($e);
            }

            // Phase E4b: those whose term has ended, renewed or expired - their periods of it invoiced above - and those renewing soon reminded.
            try {
                $this->renewals->run($workspace, $today);
            } catch (Throwable $e) {
                report($e);
            }

            // Phase G2a: overdue invoices reminded, and Past Due as they stand - once the day's invoices are made.
            try {
                $this->dunning->run($workspace, $today);
            } catch (Throwable $e) {
                report($e);
            }

            // Phase F2: those ended - cancelled or expired above, or before - their last usage invoiced on an invoice of its own.
            try {
                $billed += $this->lastUsage->run($workspace, $today);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $billed;
    }

    /** The Recurring Invoices page, at the user's locations. */
    public function list(Workspace $workspace, array $filters, int $perPage): LengthAwarePaginator
    {
        // Phase G1: the business's day, for the Overdue filter.
        return $this->periods->paginateFor($workspace, [...$filters, 'today' => $this->today($workspace)], $perPage, $this->access->locations());
    }

    /** Subscription $id's periods, the latest first. */
    public function periodsOf(Workspace $workspace, int $id, int $perPage): LengthAwarePaginator
    {
        return $this->periods->paginateOf($this->find($workspace, $id), $perPage);
    }

    /**
     * Under Generate Invoices: $id's next period invoiced now - due, failed
     * before, or ahead of its day - as the schedule would, on an invoice of
     * its own; late when its day has passed.
     */
    public function invoiceNow(Workspace $workspace, User $user, int $id): CustomerSubscriptionPeriod
    {
        $subscription = $this->find($workspace, $id);

        if (! $subscription->onSchedule()) {
            $this->refuse(match (true) {
                $subscription->isTrialing() => "{$subscription->number} is in its trial: it is invoiced once it is active.",
                $subscription->hasEnded()   => "{$subscription->number} has ended: nothing more is invoiced for it.",
                default                     => "{$subscription->number} is a draft: it is invoiced once it is active.",
            });
        }

        $this->checkBills($workspace);

        $period = $this->next($workspace, $subscription->id, $this->today($workspace), $user, true);

        // Phase E2a: periods begun while it was paused, its billing stopped, passed over as not billed - then its next invoiced.
        for ($passed = 0; $period?->status === CustomerSubscriptionPeriod::PAUSED && $passed < self::MOST_PASSED; $passed++) {
            $period = $this->next($workspace, $subscription->id, $this->today($workspace), $user, true);
        }

        if ($period?->status === CustomerSubscriptionPeriod::FAILED) {
            $this->refuse("Its invoice could not be made: {$period->note}");
        }

        return $this->periods->loadShown($period ?? $this->refuse(match (true) {
            $subscription->isCancelling() => "{$subscription->number} is cancelled from {$subscription->cancels_on->format('d M Y')}: nothing more is invoiced for it.",
            // Phase E4b: its term over, not renewed.
            $subscription->hasTerm() && ! $subscription->renews() && $this->reckon->endedBy($subscription, $this->reckon->next($subscription))
                => "{$subscription->number}'s term ends on ".CarbonImmutable::parse($this->reckon->term($subscription)['ends_on'])->format('d M Y').' and it is not renewed: nothing after it is invoiced.',
            $subscription->isPaused() && $subscription->pause?->extendsTerm() => "{$subscription->number} is paused, its term extended: its next billing period waits till it resumes, its days moved on by the days paused. Resume it first.",
            $subscription->isPaused()     => "{$subscription->number} is paused, its billing stopped: no period that begins while it is paused is invoiced. Resume it first.",
            default                       => "{$subscription->number} has no period to invoice.",
        }));
    }

    /**
     * Under Generate Invoices: period $id invoiced again - its draft deleted
     * in Sales, or its invoice voided - as its subscription says, on an
     * invoice of its own. An authorised adjustment (20.39): its earlier
     * invoice, if any, stays void. Not once its subscription has ended
     * (Phase D1): a trial's one-time charges voided after it, stay so - but
     * (Phase F2) for its last usage, billed once it ended.
     */
    public function invoiceAgain(Workspace $workspace, User $user, int $id): CustomerSubscriptionPeriod
    {
        $period = $this->periods->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Billing period not found.');

        $this->checkBills($workspace);

        $period = DB::transaction(function () use ($workspace, $user, $period) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $period->customer_subscription_id);
            $period       = $this->periods->findOf($subscription, $period->id);
            $invoice      = $period->invoice;

            if ($subscription->hasEnded() && ! $period->isUsage()) {
                $this->refuse("{$subscription->number} has ended: nothing more is invoiced for it.");
            }

            if ($period->status !== CustomerSubscriptionPeriod::INVOICED || ($invoice && $invoice->status !== SalesDocumentStatus::Void)) {
                $this->refuse(match (true) {
                    // Phase E2a.
                    $period->status === CustomerSubscriptionPeriod::PAUSED   => "{$period->reference()} is not billed: it began while {$subscription->number} was paused, its billing stopped.",
                    $period->status !== CustomerSubscriptionPeriod::INVOICED => "{$period->reference()} is not invoiced: use Invoice Now on its subscription.",
                    $invoice->isDraft()                                      => "{$period->reference()} has its draft invoice already: review it in Sales, or delete it there to invoice it again.",
                    default                                                  => "{$period->reference()} has its invoice {$invoice->number} already. Void it in Sales first, to invoice it again.",
                });
            }

            $made = $this->invoicing->make($workspace, $subscription, $period, $this->today($workspace), $subscription->invoice_method !== CustomerSubscription::INVOICE_DRAFT, $user)
                ?? $this->refuse("{$period->reference()} has nothing to bill.");

            // Its earlier invoice, read above, forgotten: what follows tells and e-mails the new one.
            return $this->periods->update($period, [
                'sales_document_id' => $made->id,
                'invoiced_on'       => $this->today($workspace),
                'sent_as'           => $made->isDraft() ? CustomerSubscriptionPeriod::SENT_DRAFT : CustomerSubscriptionPeriod::SENT_ISSUED,
                'note'              => null,
                'attempts'          => $period->attempts + 1,
                'made_by'           => $user->id,
            ])->unsetRelation('invoice');
        });

        return $this->periods->loadShown($this->reckon->sent($workspace, [$period], 'Invoiced again')[0]);
    }

    /** Whether the schedule makes $workspace's invoices: Subscriptions on, recurring invoices not held back by izSuite (Doc 15 section 15.12), and the business neither shut nor read-only. */
    private function bills(Workspace $workspace): bool
    {
        return WorkspaceApps::for($workspace)->has('subscriptions')
            && Features::enabled(FeatureCatalog::RECURRING_INVOICES, $workspace)
            && ! BusinessStatus::isShut((string) $workspace->status)
            && ! BusinessStatus::isReadOnly((string) $workspace->status);
    }

    private function checkBills(Workspace $workspace): void
    {
        if (! Features::enabled(FeatureCatalog::RECURRING_INVOICES, $workspace)) {
            $this->refuse('Recurring invoices are not available for your business right now. Those missed are made once they are.');
        }

        if (! $this->bills($workspace)) {
            $this->refuse('Invoices are not made while Subscriptions is off or the business cannot be changed.');
        }
    }

    /** $subscriptionId's due periods invoiced in turn - until none is due, or one fails. Returns how many were billed. */
    private function catchUp(Workspace $workspace, int $subscriptionId, string $today): int
    {
        $billed = 0;

        for ($run = 0; $run < self::MOST_A_RUN; $run++) {
            $period = $this->next($workspace, $subscriptionId, $today, null, false);

            if ($period === null || $period->status === CustomerSubscriptionPeriod::FAILED) {
                break;
            }

            // Phase E2a: one kept as not billed - begun while its billing was stopped - is not counted.
            $billed += $period->status === CustomerSubscriptionPeriod::PAUSED ? 0 : 1;
        }

        return $billed;
    }

    /**
     * $subscriptionId's next period invoiced on an invoice of its own - once
     * its day has come by $today, or at once when $now (by hand). Null: not
     * active, or nothing due. A failure keeps the period, failed, with why.
     */
    private function next(Workspace $workspace, int $subscriptionId, string $today, ?User $user, bool $now): ?CustomerSubscriptionPeriod
    {
        $at = null;

        try {
            $period = DB::transaction(function () use ($workspace, $subscriptionId, $today, $user, $now, &$at) {
                $subscription = $this->subscriptions->lockForBilling($workspace, $subscriptionId);

                if (! $subscription?->onSchedule() || ! $subscription->next_invoice_date) {
                    return null;
                }

                $next = $this->reckon->next($subscription);

                // Phase E3a: by hand, not ahead of a plan change still to come before it - refused before anything is kept.
                if ($now) {
                    $this->planChanges->checkAhead($workspace, $subscription, $next['starts_on'], $today);
                    // Phase E4a: nor ahead of a price change still waiting for its customer's answer.
                    $this->priceChanges->checkAhead($workspace, $subscription, $next['starts_on'], $today);
                }

                $at = $next;

                // Phase E1: nothing from the day it is cancelled. Phase E2b: nor, paused with its term extended, from the pause - its days move on as it resumes.
                // Phase E4b: nor after its term, where it is not renewed.
                if ($this->reckon->cancelledBy($subscription, $at) || $this->reckon->endedBy($subscription, $at) || $this->reckon->heldFor($subscription, $at)) {
                    return null;
                }

                // Phase E2a: a period begun while its billing was stopped by a pause is kept as not billed once it has begun -
                // not before: it may be resumed first. While it is paused, nothing of it is invoiced by hand.
                if ($this->reckon->pausedFor($subscription, $at)) {
                    if ($at['starts_on'] > $today || ($now && $subscription->isPaused())) {
                        return null;
                    }

                    $period = $this->reckon->skip($subscription, $at, $user);
                    $this->subscriptions->update($subscription, ['next_invoice_date' => $this->reckon->billOnAfter($subscription, $at['sequence'])]);

                    return $period;
                }

                // Phase E4c: its renewed term's first period - its plan's current prices taken first, where it takes them at renewal.
                $this->renewals->priceDue($workspace, $subscription, $at, $today, $now);

                // Phase D2b: its change for this period's start made first, so the period is billed as it then is.
                // Phase E3b: one to a plan billed otherwise begins its billing again - the period worked out afresh.
                if ($this->changes->applyDue($workspace, $subscription, $at, $today, $now)) {
                    $at = $this->reckon->next($subscription);
                }

                if (! $now && $at['bill_on'] > $today) {
                    return null;
                }

                // Phase E3a: its plan change whose day came within an earlier period, kept waiting while that was invoiced, made from its day - its charges on this invoice.
                if ($this->planChanges->makeDue($workspace, $subscription, $at, $today)) {
                    $at = $this->reckon->next($subscription);

                    if (! $now && $at['bill_on'] > $today) {
                        return null;
                    }
                }

                $late   = $this->reckon->late($workspace, $subscription, $at, $today);
                $draft  = $this->reckon->asDraft($workspace, $subscription, $late);
                $period = $this->reckon->begin($subscription, $at, $today, $late, $user);
                $period = $this->reckon->finish($subscription, $period, $this->invoicing->make($workspace, $subscription, $period, $today, ! $draft, $user), $draft);

                $this->subscriptions->update($subscription, ['next_invoice_date' => $this->reckon->billOnAfter($subscription, $at['sequence'])]);

                return $period;
            });
        } catch (Throwable $e) {
            if ($at === null) {
                throw $e;
            }

            return $this->reckon->failed($workspace, $subscriptionId, $at, $e, $user);
        }

        return $period ? $this->reckon->sent($workspace, [$period], null)[0] : null;
    }

    private function find(Workspace $workspace, int $id): CustomerSubscription
    {
        return $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');
    }

    /** The business's day - for a recurring invoice's Overdue too (Phase G1). */
    public function today(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->toDateString();
    }
}
