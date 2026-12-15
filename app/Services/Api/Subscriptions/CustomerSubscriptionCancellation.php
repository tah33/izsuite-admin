<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionChangeRepository;
use App\Repositories\User\CustomerSubscriptionEventRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * An active subscription cancelled (Doc 20 section 20.22 - Phase E1), why
 * and at whose request kept with it:
 *
 * - at once, under Cancel Immediately: Cancelled, never billed again;
 * - as its billing period ends, or on a day chosen, under the new Schedule
 *   Cancellation: Cancellation Scheduled (20.10) - billed until then, kept
 *   after all (Keep Subscription), or cancelled by the hourly schedule on
 *   its day, its periods before it invoiced first. Billed in arrears, as its
 *   period ends alone: its period is billed whole as it ends.
 *
 * Its unused days - from its cancellation to the end of the billing period
 * it falls in - are credited on a credit note of that period's invoice
 * (CustomerSubscriptionCancellationCredit), where its plan prorates and it
 * is asked for, under Process Credits and Refunds; a scheduled one's as it
 * is cancelled, made for whoever scheduled it. Nothing is refunded: that is
 * Sales' (20.22). A change waiting for a renewal it will not reach is
 * cancelled with it. Each step is kept in its history, and logged.
 *
 * Phase E2a: a paused one is cancelled at once - its pause kept as it was,
 * never resumed - or resumed first, to schedule its cancellation. Phase
 * E2c: paused with a prorated adjustment, nothing more is credited - its
 * days from the pause were credited then; resumed, the rest of the period
 * charged as it resumed is credited from the invoice that charged it.
 *
 * Phase H2b: its customer's own, from their portal (scheduleByCustomer()).
 *
 * Phase G2b: cancelled by the schedule for its overdue invoices
 * (cancelUnpaid()), as the business's rules say.
 */
class CustomerSubscriptionCancellation
{
    use RefusesConflicts;

    public const IMMEDIATELY = 'subscriptions.subscriptions.cancel';

    public const SCHEDULE = 'subscriptions.subscriptions.schedule_cancellation';

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionChangeRepository $changes,
        protected CustomerSubscriptionEventRepository $events,
        protected CustomerSubscriptionCancellationCredit $credits,
        protected CustomerSubscriptionChangeQuote $quotes,
        protected CustomerSubscriptionPeriods $reckon,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /** What $data would do: nothing kept. */
    public function preview(Workspace $workspace, int $id, User $user, array $data): array
    {
        $subscription = $this->subscriptions->forChanging($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        // A preview changes nothing: no entry - nor LogApiWriteActivity's generic one for its POST.
        ActivityLogService::skipForThisRequest();

        return $this->quote($workspace, $subscription, $user, $data, $this->today($workspace));
    }

    /** Cancelled at once, or its cancellation scheduled, as $data says. */
    public function cancel(Workspace $workspace, int $id, User $user, array $data): CustomerSubscription
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        $today = $this->today($workspace);

        [$subscription, $quote] = DB::transaction(function () use ($workspace, $id, $user, $data, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $quote        = $this->quote($workspace, $subscription, $user, $data, $today);
            $now          = $quote['when'] === CustomerSubscription::CANCEL_NOW;
            $from         = $subscription->status; // Phase E2a: active, or paused - its pause kept as it was, never resumed

            $this->subscriptions->update($subscription, [
                'status'              => $now ? CustomerSubscription::CANCELLED : CustomerSubscription::CANCELLATION_SCHEDULED,
                'cancels_on'          => $quote['cancels_on'],
                'cancel_when'         => $quote['when'],
                'cancel_reason'       => $quote['reason'],
                'cancel_requested_by' => $quote['requested_by'],
                'cancel_credit'       => $quote['credit'] !== null,
                'cancel_scheduled_by' => $user->id,
                'cancel_scheduled_at' => now(),
                'cancel_from_portal'  => false,
                'updated_by'          => $user->id,
                ...($now ? ['ended_at' => now(), 'ended_by' => $user->id, 'end_reason' => $quote['reason'], 'next_invoice_date' => null] : []),
            ]);
            $this->dropChangeBefore($subscription, $quote['cancels_on'], $user);

            if ($now) {
                $this->subscriptions->update($subscription, ['cancel_credit_note_id' => $quote['credit'] ? $this->credit($workspace, $subscription, $quote['credit'], $today, $user) : null]);
            }

            $this->events->record($subscription, $now ? CustomerSubscriptionEvent::CANCELLED : CustomerSubscriptionEvent::CANCELLATION_SCHEDULED, $from, $quote['cancels_on'], $quote['reason'], $user);

            return [$subscription, $quote];
        });

        ActivityLogService::record('updated', $quote['when'] === CustomerSubscription::CANCEL_NOW
            ? "Cancelled subscription {$subscription->number}: {$quote['reason']}"
            : "Scheduled subscription {$subscription->number}'s cancellation for {$this->day($workspace, $quote['cancels_on'])}: {$quote['reason']}", $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /**
     * Phase H2b: the day its customer's own cancellation, from their portal,
     * would take effect - as its billing period ends; with a term that renews,
     * as its term ends, not renewed - none: active no more, or its term ends
     * it anyway.
     */
    public function customerCancelsOn(CustomerSubscription $subscription, string $today): ?string
    {
        if ($subscription->status !== CustomerSubscription::ACTIVE) {
            return null;
        }

        $term = $this->reckon->term($subscription);

        return match (true) {
            $term === null           => $this->quotes->nextRenewal($subscription, $today),
            $subscription->renews()  => $term['renews_on'],
            default                  => null,
        };
    }

    /**
     * Phase H2b: its cancellation scheduled by its customer, from their portal,
     * for the day customerCancelsOn() gives - by no member, nothing credited;
     * kept, or cancelled on its day, as any scheduled one is. Refused once it
     * may no longer be.
     *
     * @return array{0: CustomerSubscription, 1: string} it, and the day it is cancelled on
     */
    public function scheduleByCustomer(Workspace $workspace, int $id, string $reason): array
    {
        $today = $this->today($workspace);

        return DB::transaction(function () use ($workspace, $id, $reason, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $on           = $this->customerCancelsOn($subscription, $today) ?? $this->refuse("{$subscription->number} may not be cancelled so.");

            $this->subscriptions->update($subscription, [
                'status'              => CustomerSubscription::CANCELLATION_SCHEDULED,
                'cancels_on'          => $on,
                'cancel_when'         => $subscription->hasTerm() ? CustomerSubscription::CANCEL_DATE : CustomerSubscription::CANCEL_PERIOD_END,
                'cancel_reason'       => $reason,
                'cancel_requested_by' => 'customer',
                'cancel_credit'       => false,
                'cancel_scheduled_by' => null,
                'cancel_scheduled_at' => now(),
                'cancel_from_portal'  => true,
                'updated_by'          => null,
            ]);
            $this->dropChangeBefore($subscription, $on, null);
            $this->events->record($subscription, CustomerSubscriptionEvent::CANCELLATION_SCHEDULED, CustomerSubscription::ACTIVE, $on, $reason, null, byCustomer: true);

            return [$subscription, $on];
        });
    }

    /** Its scheduled cancellation withdrawn: active again, billed on as it was. */
    public function keep(Workspace $workspace, int $id, User $user): CustomerSubscription
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        $subscription = DB::transaction(function () use ($workspace, $id, $user) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            if (! $subscription->isCancelling()) {
                $this->refuse("{$subscription->number} is not to be cancelled.");
            }

            $this->subscriptions->update($subscription, [
                'status' => CustomerSubscription::ACTIVE, 'cancels_on' => null, 'cancel_when' => null, 'cancel_reason' => null, 'cancel_requested_by' => null,
                'cancel_credit' => false, 'cancel_scheduled_by' => null, 'cancel_scheduled_at' => null, 'cancel_from_portal' => false, 'updated_by' => $user->id,
            ]);
            $this->events->record($subscription, CustomerSubscriptionEvent::CANCELLATION_WITHDRAWN, CustomerSubscription::CANCELLATION_SCHEDULED, $this->today($workspace), null, $user);

            return $subscription;
        });

        ActivityLogService::record('updated', "Kept subscription {$subscription->number}: its cancellation withdrawn", $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /**
     * The schedule's, after its invoices: each subscription whose day has
     * come cancelled - once its periods before it are invoiced. Returns how
     * many were cancelled.
     */
    public function run(Workspace $workspace, string $today): int
    {
        $done = 0;

        foreach ($this->subscriptions->cancellationsDue($workspace, $today) as $id) {
            try {
                $done += $this->end($workspace, $id, $today) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $done;
    }

    /** Cancelled on its day: its unused days credited where it was asked for - as its scheduler - or why not. */
    private function end(Workspace $workspace, int $id, string $today): bool
    {
        $ended = DB::transaction(function () use ($workspace, $id, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $on           = $subscription?->cancels_on?->toDateString();

            // Its periods before its day are invoiced first - one failed waits to be tried again.
            if (! $subscription?->isCancelling() || $on > $today || ($subscription->next_invoice_date && $this->reckon->next($subscription)['starts_on'] < $on)) {
                return null;
            }

            $credit = $subscription->cancel_credit ? $this->credits->quote($subscription, $on) : null;
            $user   = $subscription->cancelScheduler;
            $note   = $credit !== null && $credit['why'] === null && $user !== null ? $this->credit($workspace, $subscription, $credit, $today, $user) : null;
            $why    = $credit === null ? null : ($credit['why'] ?? ($user === null ? 'Its unused days were not credited: whoever scheduled it is no longer here.' : null));

            $this->subscriptions->update($subscription, [
                'status' => CustomerSubscription::CANCELLED, 'ended_at' => now(), 'ended_by' => null, 'end_reason' => $subscription->cancel_reason,
                'next_invoice_date' => null, 'cancel_credit_note_id' => $note,
            ]);
            $this->dropChangeBefore($subscription, $on, null);
            $this->events->record($subscription, CustomerSubscriptionEvent::CANCELLED, CustomerSubscription::CANCELLATION_SCHEDULED, $on, $why ?? $subscription->cancel_reason, null);

            return $subscription;
        });

        if ($ended !== null) {
            ActivityLogService::record('updated', "Subscription {$ended->number} cancelled on {$this->day($workspace, $ended->cancels_on->toDateString())}, as scheduled", $ended, ['source' => 'system']);
        }

        return $ended !== null;
    }

    /**
     * What $data does: when it is cancelled and why, at whose request, and
     * the credit of its unused days - where its plan prorates and it is
     * asked for - or why there is none. Refused as things are, with why.
     */
    private function quote(Workspace $workspace, CustomerSubscription $subscription, User $user, array $data, string $today): array
    {
        // Phase E2a: a paused one is cancelled at once - or resumed first, to schedule its cancellation.
        if ($subscription->status !== CustomerSubscription::ACTIVE && ! ($subscription->isPaused() && $data['when'] === CustomerSubscription::CANCEL_NOW)) {
            $this->refuse(match (true) {
                $subscription->isPaused()     => "{$subscription->number} is paused: resume it first, to schedule its cancellation - or cancel it at once.",
                $subscription->isTrialing()   => "{$subscription->number} is in its trial: cancel its trial instead.",
                $subscription->isCancelling() => "{$subscription->number} is to be cancelled on {$this->day($workspace, $subscription->cancels_on->toDateString())} already: keep it first, to cancel it otherwise.",
                $subscription->isDraft()      => "{$subscription->number} is a draft: delete it instead.",
                default                       => "{$subscription->number} has ended: it is kept as it was.",
            });
        }

        $when = $data['when'];

        if (! $this->access->allows($user, $workspace, $when === CustomerSubscription::CANCEL_NOW ? self::IMMEDIATELY : self::SCHEDULE)) {
            abort(403, $when === CustomerSubscription::CANCEL_NOW ? 'Cancelling it at once needs Cancel Immediately.' : 'Scheduling its cancellation needs Schedule Cancellation.');
        }

        $this->fail('when', $subscription->timing === CustomerPlan::IN_ARREARS && $when !== CustomerSubscription::CANCEL_PERIOD_END
            ? 'It is billed in arrears: its period is billed whole as it ends. '.($subscription->isPaused() ? 'Resume it, then cancel it as its billing period ends.' : 'Cancel it as its billing period ends.') : null);

        $date = $data['date'] ?? null;

        $this->fail('date', $when === CustomerSubscription::CANCEL_DATE && ($date <= $today || $date > CarbonImmutable::parse($today)->addYear()->toDateString())
            ? 'Choose a day after today, within a year.' : null);

        // Phase E4b: with a term, by the day its next would begin - it is not renewed once its cancellation is scheduled.
        $term = $when === CustomerSubscription::CANCEL_DATE ? $this->reckon->term($subscription) : null;

        $this->fail('date', $term !== null && $date > $term['renews_on'] ? "Choose a day by {$this->day($workspace, $term['renews_on'])}, as its term ends." : null);

        $cancelsOn = match ($when) {
            CustomerSubscription::CANCEL_NOW        => $today,
            CustomerSubscription::CANCEL_PERIOD_END => $this->quotes->nextRenewal($subscription, $today),
            default                                 => $date,
        };
        $prorates = in_array($subscription->proration, [CustomerPlan::PRORATE_IMMEDIATE, CustomerPlan::PRORATE_NEXT_INVOICE], true);
        // Phase E2b: paused, its term extended - the days of its period from the day it was paused were kept for it: unused.
        // Phase E2c: paused with a prorated adjustment, those were credited as it was paused - nothing more is.
        $extended = $subscription->isPaused() && $subscription->pause?->extendsTerm();
        $credited = $subscription->isPaused() && $subscription->pause?->prorates();
        $unused   = $prorates && ! $credited ? $this->credits->quote($subscription, $extended ? $subscription->pause->paused_on->toDateString() : $cancelsOn) : null;
        $credit   = $unused !== null && ($data['credit'] ?? true) ? $unused : null;

        if ($credit !== null && ! $this->access->allows($user, $workspace, CustomerSubscriptionChangeQuote::CREDITS)) {
            $this->refuse('Crediting its unused days needs Process Credits and Refunds: cancel it without crediting them.');
        }

        // At once, the credit is made now: its invoice must allow it. Later, it is made as it is cancelled.
        if ($credit !== null && $when === CustomerSubscription::CANCEL_NOW && $credit['why'] !== null) {
            $this->refuse("{$credit['why']} Cancel it without crediting its unused days, or as its billing period ends.");
        }

        return [
            'when'         => $when,
            'cancels_on'   => $cancelsOn,
            'reason'       => trim($data['reason']),
            'requested_by' => $data['requested_by'],
            'offered'      => $unused !== null,
            'not_offered'  => match (true) {
                $unused !== null                                   => null,
                ! $prorates                                        => 'policy',
                $credited                                          => 'paused',
                $subscription->timing === CustomerPlan::IN_ARREARS => 'arrears',
                default                                            => 'none_unused',
            },
            'credit'       => $credit,
        ];
    }

    /**
     * Phase G2b: cancelled at once by the schedule for its overdue invoices -
     * Past Due, or suspended (its pause kept as it was, never resumed) - at
     * the business's request: billed in arrears too, what it owes being its
     * overdue invoices; its unused days not credited; a change waiting for a
     * renewal cancelled with it. Returns whether it was, as things are.
     */
    public function cancelUnpaid(Workspace $workspace, int $id, string $today, string $reason): bool
    {
        return DB::transaction(function () use ($id, $workspace, $today, $reason) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $from         = $subscription?->status;

            if (! in_array($from, [CustomerSubscription::ACTIVE, CustomerSubscription::PAUSED], true) || $subscription->dunning === null) {
                return false;
            }

            $this->subscriptions->update($subscription, [
                'status'              => CustomerSubscription::CANCELLED,
                'cancels_on'          => $today,
                'cancel_when'         => CustomerSubscription::CANCEL_NOW,
                'cancel_reason'       => $reason,
                'cancel_requested_by' => 'business',
                'cancel_credit'       => false,
                'cancel_scheduled_by' => null,
                'cancel_scheduled_at' => now(),
                'ended_at'            => now(),
                'ended_by'            => null,
                'end_reason'          => $reason,
                'next_invoice_date'   => null,
            ]);
            $this->dropChangeBefore($subscription, $today, null);
            $this->events->record($subscription, CustomerSubscriptionEvent::CANCELLED, $from, $today, $reason, null);

            return true;
        });
    }

    /** Its credit note of $credit, issued now, made by $user. Returns its id. */
    private function credit(Workspace $workspace, CustomerSubscription $subscription, array $credit, string $today, User $user): int
    {
        return $this->credits->issue(
            $workspace, $credit, $today, $user,
            "Subscription {$subscription->number} cancelled: its unused days, {$credit['period']['days']} of {$credit['period']['of_days']}.",
            "Made by Subscriptions as {$subscription->number} was cancelled: {$subscription->cancel_reason}",
        )->id;
    }

    /** Its change waiting for a renewal on or after it is cancelled, cancelled with it: it would never be made. */
    private function dropChangeBefore(CustomerSubscription $subscription, string $cancelsOn, ?User $user): void
    {
        $waiting = $this->changes->scheduledOf($subscription);

        if ($waiting !== null && $waiting->effective_on->toDateString() >= $cancelsOn) {
            $this->changes->update($waiting, ['status' => CustomerSubscriptionChange::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $user?->id]);
        }
    }

    /** Refused at $field with $message - none, nothing refused. */
    private function fail(string $field, ?string $message): void
    {
        if ($message !== null) {
            throw ValidationException::withMessages([$field => $message]);
        }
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
