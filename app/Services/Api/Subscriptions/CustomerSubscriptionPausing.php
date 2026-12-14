<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionChangeRepository;
use App\Repositories\User\CustomerSubscriptionEventRepository;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * An active subscription paused and resumed (Doc 20 section 20.20 - Phase
 * E2a), under the new Pause and Resume:
 *
 * - paused from today - why, the day it is expected to resume (the hourly
 *   schedule resumes it then; none: by hand), its billing meanwhile and its
 *   service access (kept or suspended - for the business to act on) -
 *   Paused (20.10's status) until resumed;
 * - its billing stopped: each billing period that begins while it is
 *   paused is kept as not billed once it has begun; one begun before is
 *   billed as before, and its invoices already issued stay payable (20.20).
 *   Continued: it is invoiced as before;
 * - resumed by hand from today, or by the schedule on its day: active
 *   again, its periods begun while it was paused kept as not billed, so its
 *   next invoice is the one it will make - for the first period beginning
 *   from then (20.20: its next billing date recalculated).
 * - Phase E2b, its term extended (20.20's "Extend the Subscription term"):
 *   nothing from the pause is billed while it lasts - a period begun before
 *   it is billed as before; as it resumes, the period it was paused in goes
 *   on for the days it had left, and its billing days move on by the days
 *   paused (its billing re-anchored, kept on the pause).
 * - Phase E2c, a prorated adjustment (20.20's "Apply prorated adjustment"):
 *   its billing stopped as above; as it is paused, the period it is paused
 *   in credited from that day - billed in arrears, billed as it ends for its
 *   days not paused - and as it resumes, the rest of the period it resumes
 *   in charged by its plan's proration (CustomerSubscriptionPauseAdjustment).
 *
 * Only an active one is paused: not one in its trial, to be cancelled, with
 * a change waiting for its renewal - or, its billing stopped, before its
 * first billing period has begun: its partial days and one-time charges are
 * billed with it. Each pause is kept (CustomerSubscriptionPause) and in its
 * history - its pause history (20.20's rule) - and logged.
 *
 * Phase G2b: suspended by the schedule for its overdue invoices
 * (CustomerSubscriptionSuspension) - a pause of its own, its billing stopped
 * and its service access suspended - resumed only as it is reinstated, once
 * they are paid: not by hand, nor on a day.
 */
class CustomerSubscriptionPausing
{
    use RefusesConflicts;

    /** At most this many periods reckoned or kept at once: a daily plan paused for a year. */
    private const MOST = 400;

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionChangeRepository $changes,
        protected CustomerSubscriptionEventRepository $events,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerSubscriptionPeriods $reckon,
        protected CustomerSubscriptionSchedule $schedule,
        protected CustomerSubscriptionPauseAdjustment $adjustment,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /** What $data would do, paused by $user: nothing kept. */
    public function preview(Workspace $workspace, int $id, User $user, array $data): array
    {
        $subscription = $this->subscriptions->forChanging($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        // A preview changes nothing: no entry - nor LogApiWriteActivity's generic one for its POST.
        ActivityLogService::skipForThisRequest();

        return $this->quote($workspace, $subscription, $user, $data, $this->today($workspace));
    }

    /** Paused from today, as $data says. */
    public function pause(Workspace $workspace, int $id, User $user, array $data): CustomerSubscription
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        $today = $this->today($workspace);

        [$subscription, $quote, $told] = DB::transaction(function () use ($workspace, $id, $user, $data, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $quote        = $this->quote($workspace, $subscription, $user, $data, $today);

            $this->subscriptions->update($subscription, ['status' => CustomerSubscription::PAUSED, 'updated_by' => $user->id]);
            $pause = $this->subscriptions->createPause($subscription, [
                'paused_on' => $today, 'resumes_on' => $quote['resumes_on'], 'reason' => $quote['reason'],
                'billing'   => $quote['billing'], 'access' => $quote['access'], 'paused_by' => $user->id,
            ]);
            // Phase E2c: its adjustment as it is paused - the credit of its days from today.
            $told = $quote['adjustment'] === null ? null : $this->adjustment->paused($workspace, $subscription, $pause, $quote['adjustment'], $today, $user);
            $this->events->record($subscription, CustomerSubscriptionEvent::PAUSED, CustomerSubscription::ACTIVE, $today, "{$quote['reason']} - {$this->terms($workspace, $quote)}".($told ? " - {$told}." : ''), $user);

            return [$subscription, $quote, $told];
        });

        ActivityLogService::record('updated', "Paused subscription {$subscription->number}, {$this->terms($workspace, $quote)}".($told ? " - {$told}" : '').": {$quote['reason']}", $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /** A paused one's day to resume changed - none: resumed by hand. */
    public function reschedule(Workspace $workspace, int $id, User $user, array $data): CustomerSubscription
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        $today     = $this->today($workspace);
        $resumesOn = $data['resumes_on'] ?? null;

        $subscription = DB::transaction(function () use ($workspace, $id, $user, $today, $resumesOn) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            if (! $subscription->isPaused()) {
                $this->refuse("{$subscription->number} is not paused.");
            }

            $this->refuseSuspended($subscription);
            $this->checkResumesOn($resumesOn, $today);
            $this->subscriptions->updatePause($subscription->pause, ['resumes_on' => $resumesOn]);
            $this->subscriptions->update($subscription, ['updated_by' => $user->id]);

            return $subscription;
        });

        ActivityLogService::record('updated', $resumesOn === null
            ? "Subscription {$subscription->number} to be resumed by hand"
            : "Subscription {$subscription->number} to resume on {$this->day($workspace, $resumesOn)}", $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /** Resumed from today, by hand. */
    public function resume(Workspace $workspace, int $id, User $user): CustomerSubscription
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        $today = $this->today($workspace);

        [$subscription, [$told, $billed]] = DB::transaction(function () use ($workspace, $id, $user, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            if (! $subscription->isPaused()) {
                $this->refuse("{$subscription->number} is not paused.");
            }

            $this->refuseSuspended($subscription);

            return [$subscription, $this->back($workspace, $subscription, $today, $today, $user)];
        });

        ActivityLogService::record('updated', "Resumed subscription {$subscription->number}{$told}", $subscription, ['source' => 'api']);
        $this->send($workspace, $billed);

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /**
     * Phase G2b: suspended by the schedule from $today for its overdue
     * invoices, Past Due so long - paused, its billing stopped and its service
     * access suspended, until they are paid (reinstate()). A change waiting
     * for its renewal is cancelled: it would never be made meanwhile. Returns
     * what its log entry adds - null: not suspended, as things are.
     */
    public function suspend(Workspace $workspace, int $id, string $today, string $reason): ?string
    {
        return DB::transaction(function () use ($workspace, $id, $today, $reason) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            if ($subscription?->status !== CustomerSubscription::ACTIVE || $subscription->dunning !== CustomerSubscription::PAST_DUE || ! $this->begun($subscription, $today)) {
                return null;
            }

            $waiting = $this->changes->scheduledOf($subscription);
            $on      = $waiting === null ? null : $this->day($workspace, $waiting->effective_on->toDateString());

            if ($waiting !== null) {
                $this->changes->update($waiting, ['status' => CustomerSubscriptionChange::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => null]);
            }

            $this->subscriptions->update($subscription, ['status' => CustomerSubscription::PAUSED, 'dunning' => CustomerSubscription::SUSPENDED]);
            $this->subscriptions->createPause($subscription, [
                'paused_on' => $today, 'resumes_on' => null, 'reason' => $reason,
                'billing'   => CustomerSubscriptionPause::STOP, 'access' => CustomerSubscriptionPause::SUSPEND, 'paused_by' => null,
            ]);
            $this->events->record($subscription, CustomerSubscriptionEvent::SUSPENDED, CustomerSubscription::ACTIVE, $today, $reason.($waiting === null ? '' : " Its change {$waiting->number}, waiting for {$on}, cancelled."), null);

            return $waiting === null ? '' : " - its change {$waiting->number}, waiting for {$on}, cancelled";
        });
    }

    /**
     * Phase G2b: reinstated from $today, none of its invoices overdue - by
     * whoever settled the last ($user), or the schedule: active again as its
     * pause ends (back()), billed from its next billing period, no longer
     * marked. Returns what its log entry adds - null: it was not suspended.
     */
    public function reinstate(Workspace $workspace, int $id, string $today, ?User $user): ?string
    {
        return DB::transaction(function () use ($workspace, $id, $today, $user) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            if (! $subscription?->isPaused() || $subscription->dunning !== CustomerSubscription::SUSPENDED) {
                return null;
            }

            $this->subscriptions->update($subscription, ['dunning' => null, 'past_due_on' => null]);

            return $this->back($workspace, $subscription, $today, $today, $user, true)[0];
        });
    }

    /**
     * Whether its billing can stop: its first period carries its partial days
     * and one-time charges - never passed over, nor (E2b) moved on - so once
     * it is billed, or has begun.
     */
    private function begun(CustomerSubscription $subscription, string $today): bool
    {
        $kept = $this->periods->findBySequence($subscription, 0);

        return ($kept !== null && $kept->status !== CustomerSubscriptionPeriod::FAILED) || $this->reckon->at($subscription, 0)['starts_on'] < $today;
    }

    /** Phase G2b: suspended, it is reinstated as its overdue invoices are paid - not resumed by hand, nor on a day. */
    private function refuseSuspended(CustomerSubscription $subscription): void
    {
        if ($subscription->dunning === CustomerSubscription::SUSPENDED) {
            $this->refuse("{$subscription->number} is suspended for its overdue invoices: it is reinstated once they are paid.");
        }
    }

    /**
     * The schedule's, before its invoices: each paused subscription whose
     * day to resume has come resumed from that day. Returns how many.
     */
    public function run(Workspace $workspace, string $today): int
    {
        $done = 0;

        foreach ($this->subscriptions->resumesDue($workspace, $today) as $id) {
            try {
                $done += $this->resumeDue($workspace, $id, $today) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $done;
    }

    private function resumeDue(Workspace $workspace, int $id, string $today): bool
    {
        $resumed = DB::transaction(function () use ($workspace, $id, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $on           = $subscription?->pause?->resumes_on?->toDateString();

            if (! $subscription?->isPaused() || $on === null || $on > $today) {
                return null;
            }

            return [$subscription, $on, ...$this->back($workspace, $subscription, $on, $today, null)];
        });

        if ($resumed !== null) {
            [$subscription, $on, $told, $billed] = $resumed;

            ActivityLogService::record('updated', "Subscription {$subscription->number} resumed on {$this->day($workspace, $on)}, as expected{$told}", $subscription, ['source' => 'system']);
            $this->send($workspace, $billed);
        }

        return $resumed !== null;
    }

    /**
     * Active again from $on, inside the transaction holding it: its pause
     * ended then, and - its billing stopped - its periods begun while it was
     * paused kept as not billed, so its next invoice is the one it will
     * make. One kept as it began on $on or after - before it was resumed
     * that day - is billed after all. Phase E2b: its term extended - its
     * billing days moved on by the days it was paused. Phase E2c: prorated -
     * the rest of the period it resumes in charged. Returns what its log
     * entry adds - how many were not billed, how its term was extended, or
     * what was charged - and the charge's own invoice's row, made now. Phase
     * G2b: reinstated - its event Reinstated, in a suspension's words.
     *
     * @return array{0: string, 1: ?CustomerSubscriptionPeriod}
     */
    private function back(Workspace $workspace, CustomerSubscription $subscription, string $on, string $today, ?User $user, bool $reinstated = false): array
    {
        $pause = $subscription->pause;
        $as    = $reinstated ? 'suspended' : 'paused';

        $this->subscriptions->updatePause($pause, ['resumed_on' => $on, 'resumed_by' => $user?->id, 'resumed_at' => now()]);
        $this->subscriptions->update($subscription, ['status' => CustomerSubscription::ACTIVE, ...($user ? ['updated_by' => $user->id] : [])]);
        $this->subscriptions->loadPauses($subscription);

        if ($pause->stopsBilling()) {
            $first = $this->periods->dropPausedFrom($subscription, $on);

            if ($first !== null) {
                $this->subscriptions->update($subscription, ['next_invoice_date' => $this->reckon->at($subscription, $first)['bill_on']]);
            }

            for ($kept = 0; $kept < self::MOST; $kept++) {
                $at = $this->reckon->next($subscription);

                if (! $this->reckon->pausedFor($subscription, $at) || $at['starts_on'] > $today) {
                    break;
                }

                $this->reckon->skip($subscription, $at, $user);
                $this->subscriptions->update($subscription, ['next_invoice_date' => $this->reckon->billOnAfter($subscription, $at['sequence'])]);
            }
        }

        $passed  = $pause->stopsBilling() ? $this->periods->countPaused($subscription, $pause->paused_on->toDateString(), $on) : 0;
        $days    = $pause->extendsTerm() ? $this->extend($subscription, $pause, $on) : 0;
        $shift   = $subscription->anchors->last();
        // Phase E2c: the rest of the period it resumes in, charged.
        $charged = $pause->prorates() ? $this->adjustment->resumed($workspace, $subscription, $pause, $on, $today, $user) : ['told' => null, 'billed' => null];

        $this->events->record($subscription, $reinstated ? CustomerSubscriptionEvent::REINSTATED : CustomerSubscriptionEvent::RESUMED, CustomerSubscription::PAUSED, $on, match (true) {
            $days > 0 => "Its term extended by {$this->days($days)}: ".($shift->extended_sequence === null
                ? 'its next billing period begins as it resumes.'
                : "{$subscription->number}/".($shift->extended_sequence + 1)." runs until {$this->day($workspace, $shift->anchor_on->copy()->subDay()->toDateString())}, its billing days moved on from then."),
            default   => implode(' ', array_filter([
                $reinstated ? 'None of its invoices is overdue now.' : null,
                $passed > 0 ? "Not billed while it was {$as}: {$this->count($passed)}." : null,
                $charged['told'] ? ucfirst($charged['told']).'.' : null,
            ])) ?: null,
        }, $user);

        $told = match (true) {
            $days > 0 => " - its term extended by {$this->days($days)}, its next invoice on {$this->day($workspace, $subscription->next_invoice_date->toDateString())}",
            default   => implode('', array_map(fn (string $part) => " - {$part}", array_filter([
                $passed > 0 ? "{$this->count($passed)} not billed while it was {$as}" : null,
                $charged['told'],
            ]))),
        };

        return [$told, $charged['billed']];
    }

    /** Phase E2c: the charge's own invoice, made as it resumed, e-mailed as its subscription says - once kept. */
    private function send(Workspace $workspace, ?CustomerSubscriptionPeriod $billed): void
    {
        if ($billed !== null) {
            $this->reckon->sent($workspace, [$billed->load('subscription.contact')], null);
        }
    }

    /**
     * Phase E2b: its term extended as it resumes on $on - its billing
     * re-anchored by the days it was paused (extension()), kept on its pause -
     * and its next invoice the period it then bills next. Returns how many
     * days it was paused - none, resumed the day it was paused: nothing moves.
     */
    private function extend(CustomerSubscription $subscription, CustomerSubscriptionPause $pause, string $on): int
    {
        $from = $pause->paused_on->toDateString();
        $days = (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($on));

        if ($days <= 0) {
            return 0;
        }

        $this->subscriptions->updatePause($pause, $this->extension($subscription, $from, $on));
        $this->subscriptions->loadPauses($subscription);
        $this->subscriptions->update($subscription, ['next_invoice_date' => $this->reckon->next($subscription)['bill_on']]);

        return $days;
    }

    /**
     * What $data does: from today, why, its billing and service access
     * meanwhile, the day it is expected to resume - and what it means for
     * its invoices: a period begun before still billed, those beginning
     * while it is paused not billed, its next invoice once it resumes - or,
     * its billing continued, its next as before. Refused as things are.
     */
    private function quote(Workspace $workspace, CustomerSubscription $subscription, User $user, array $data, string $today): array
    {
        if ($subscription->status !== CustomerSubscription::ACTIVE) {
            $this->refuse(match (true) {
                $subscription->isPaused()     => "{$subscription->number} is paused already.",
                $subscription->isTrialing()   => "{$subscription->number} is in its trial: it can be paused once it is active.",
                $subscription->isCancelling() => "{$subscription->number} is to be cancelled on {$this->day($workspace, $subscription->cancels_on->toDateString())}: keep it first, to pause it.",
                $subscription->isDraft()      => "{$subscription->number} is a draft: it can be paused once it is active.",
                default                       => "{$subscription->number} has ended: it is kept as it was.",
            });
        }

        $waiting = $this->changes->scheduledOf($subscription);

        if ($waiting !== null) {
            $this->refuse("{$subscription->number} has change {$waiting->number} waiting for {$this->day($workspace, $waiting->effective_on->toDateString())}: cancel it first, to pause it.");
        }

        $resumesOn = $data['resumes_on'] ?? null;
        $billing   = $data['billing'];

        $this->checkResumesOn($resumesOn, $today);

        $this->fail('billing', $billing !== CustomerSubscriptionPause::CONTINUE && ! $this->begun($subscription, $today)
            ? "Its first billing period begins on {$this->day($workspace, $this->reckon->at($subscription, 0)['starts_on'])}, billed with its partial days and one-time charges: pause it once it has begun, or continue its billing meanwhile." : null);

        $stops = in_array($billing, CustomerSubscriptionPause::STOPPING, true);

        return [
            'paused_on'  => $today,
            'resumes_on' => $resumesOn,
            'reason'     => trim($data['reason']),
            'billing'    => $billing,
            'access'     => $data['access'],
            ...($billing === CustomerSubscriptionPause::EXTEND
                ? $this->extendedOutlook($subscription, $today, $resumesOn)
                : [...$this->outlook($subscription, $today, $resumesOn, $stops), 'extended' => null]),
            // Phase E2c: its prorated adjustment - the credit made now, and the charge as it resumes.
            'adjustment' => $billing === CustomerSubscriptionPause::PRORATE ? $this->adjustment->quote($workspace, $subscription, $user, $today, $resumesOn) : null,
        ];
    }

    /**
     * Phase E2b: its invoices while it is paused, its term extended: its
     * next period begun before today - in arrears, over before it - still
     * billed; the period it is paused in, going on after it resumes for the
     * days it has left (until and days none: resumed by hand); its next
     * invoice once it resumes on its day.
     */
    private function extendedOutlook(CustomerSubscription $subscription, string $today, ?string $resumesOn): array
    {
        $at    = $this->reckon->next($subscription);
        $shown = fn (array $period) => Arr::only($period, ['starts_on', 'ends_on', 'bill_on']);
        $still = ($subscription->timing === CustomerPlan::IN_ARREARS ? $at['ends_on'] : $at['starts_on']) < $today ? $shown($at) : null;
        // Resumed by hand, its days paused are not known yet: its period as it stands.
        $shift = $this->extension($subscription, $today, $resumesOn ?? $today);
        $days  = $resumesOn === null ? 0 : (int) CarbonImmutable::parse($today)->diffInDays(CarbonImmutable::parse($resumesOn));
        $until = CarbonImmutable::parse($shift['anchor_on'])->subDay();
        $next  = null;

        if ($resumesOn !== null) {
            // Its next invoice once it resumes: in advance, the period after the one extended; in arrears, that one, as it ends.
            $after = (clone $subscription)->setRelation('anchors', $subscription->anchors->concat([new CustomerSubscriptionPause($shift)]));
            $first = $shift['extended_sequence'] !== null && $subscription->timing !== CustomerPlan::IN_ARREARS ? $shift['anchor_sequence'] : ($shift['extended_sequence'] ?? $shift['anchor_sequence']);
            $next  = $shown($this->reckon->at($after, $first));
        }

        return [
            'still_billed' => $still,
            'not_billed'   => null,
            'extended'     => $shift['extended_sequence'] === null ? null : [
                'starts_on' => $shift['extended_from'],
                'ends_on'   => $until->subDays($days)->toDateString(),
                'until'     => $resumesOn === null ? null : $until->toDateString(),
                'days'      => $resumesOn === null ? null : $days,
            ],
            'next_invoice' => $next,
        ];
    }

    /**
     * Phase E2b: how a pause from $pausedOn to the day before $resumedOn
     * re-anchors $subscription's billing - the period it was paused in, under
     * way or invoiced already, goes on after it for the days it had left; from
     * the day after, its periods follow one another again. No period under
     * way - its next beginning the day it was paused, not invoiced - that one
     * begins as it resumes. Resumed the day it was paused: nothing moves.
     *
     * @return array{extended_sequence: ?int, extended_from: ?string, extended_days: ?int, anchor_on: string, anchor_sequence: int}
     */
    private function extension(CustomerSubscription $subscription, string $pausedOn, string $resumedOn): array
    {
        $paused                   = (int) CarbonImmutable::parse($pausedOn)->diffInDays(CarbonImmutable::parse($resumedOn));
        [$n, $start, $end, $own]  = $this->schedule->periodAt($subscription, $pausedOn);
        $row                      = $this->periods->findBySequence($subscription, $n);

        if ($start->toDateString() >= $pausedOn && ($row === null || $row->status === CustomerSubscriptionPeriod::FAILED)) {
            return ['extended_sequence' => null, 'extended_from' => null, 'extended_days' => null, 'anchor_on' => $resumedOn, 'anchor_sequence' => $n];
        }

        return ['extended_sequence' => $n, 'extended_from' => $start->toDateString(), 'extended_days' => $own, 'anchor_on' => $end->addDays($paused + 1)->toDateString(), 'anchor_sequence' => $n + 1];
    }

    /**
     * Its invoices while it is paused: its next period begun before today -
     * still billed - those beginning while it is paused, not billed (until
     * and periods none: until it is resumed by hand), and its next invoice
     * once it resumes on its day. Its billing continued: its next, as before.
     */
    private function outlook(CustomerSubscription $subscription, string $today, ?string $resumesOn, bool $stop): array
    {
        $at    = $this->reckon->next($subscription);
        $shown = fn (array $period) => Arr::only($period, ['starts_on', 'ends_on', 'bill_on']);

        if (! $stop) {
            return ['still_billed' => null, 'not_billed' => null, 'next_invoice' => $shown($at)];
        }

        [$still, $from, $until, $count, $next] = [null, null, null, 0, null];
        $sequence = $at['kind'] === CustomerSubscriptionPeriod::PARTIAL ? 0 : $at['sequence'];
        $still    = $at['kind'] === CustomerSubscriptionPeriod::PARTIAL ? $at : null;

        for ($i = 0; $i < self::MOST; $i++, $sequence++) {
            $period = $this->reckon->at($subscription, $sequence);

            if ($period['starts_on'] < $today) {
                $still ??= $period;

                continue;
            }

            if ($resumesOn !== null && $period['starts_on'] >= $resumesOn) {
                $next = $period;

                break;
            }

            $from ??= $period['starts_on'];

            if ($resumesOn === null) {
                break;
            }

            [$until, $count] = [$period['ends_on'], $count + 1];
        }

        return [
            'still_billed' => $still ? $shown($still) : null,
            'not_billed'   => $from === null ? null : ['from' => $from, 'until' => $until, 'periods' => $resumesOn === null ? null : $count],
            'next_invoice' => $next ? $shown($next) : null,
        ];
    }

    private function checkResumesOn(?string $resumesOn, string $today): void
    {
        $this->fail('resumes_on', $resumesOn !== null && ($resumesOn <= $today || $resumesOn > CarbonImmutable::parse($today)->addYear()->toDateString())
            ? 'Choose a day after today, within a year - or leave it blank, to resume it by hand.' : null);
    }

    /** "its billing stopped, its service access kept, to resume on 1 Mar 2027" */
    private function terms(Workspace $workspace, array $quote): string
    {
        return 'its '.match ($quote['billing']) {
            CustomerSubscriptionPause::STOP    => 'billing stopped',
            CustomerSubscriptionPause::EXTEND  => 'term extended by the days it is paused',
            CustomerSubscriptionPause::PRORATE => 'billing stopped, with a prorated adjustment',
            default                            => 'billing continued',
        }
            .', its service access '.($quote['access'] === CustomerSubscriptionPause::SUSPEND ? 'suspended' : 'kept')
            .($quote['resumes_on'] === null ? ', to be resumed by hand' : ", to resume on {$this->day($workspace, $quote['resumes_on'])}");
    }

    private function count(int $periods): string
    {
        return $periods === 1 ? '1 billing period' : "{$periods} billing periods";
    }

    private function days(int $days): string
    {
        return $days === 1 ? '1 day' : "{$days} days";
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
