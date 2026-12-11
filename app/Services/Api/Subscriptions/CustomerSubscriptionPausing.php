<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerSubscription;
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
 *
 * Only an active one is paused: not one in its trial, to be cancelled, with
 * a change waiting for its renewal - or, its billing stopped, before its
 * first billing period has begun: its partial days and one-time charges are
 * billed with it. Each pause is kept (CustomerSubscriptionPause) and in its
 * history - its pause history (20.20's rule) - and logged.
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
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /** What $data would do: nothing kept. */
    public function preview(Workspace $workspace, int $id, array $data): array
    {
        $subscription = $this->subscriptions->forChanging($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        // A preview changes nothing: no entry - nor LogApiWriteActivity's generic one for its POST.
        ActivityLogService::skipForThisRequest();

        return $this->quote($workspace, $subscription, $data, $this->today($workspace));
    }

    /** Paused from today, as $data says. */
    public function pause(Workspace $workspace, int $id, User $user, array $data): CustomerSubscription
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        $today = $this->today($workspace);

        [$subscription, $quote] = DB::transaction(function () use ($workspace, $id, $user, $data, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $quote        = $this->quote($workspace, $subscription, $data, $today);

            $this->subscriptions->update($subscription, ['status' => CustomerSubscription::PAUSED, 'updated_by' => $user->id]);
            $this->subscriptions->createPause($subscription, [
                'paused_on' => $today, 'resumes_on' => $quote['resumes_on'], 'reason' => $quote['reason'],
                'billing'   => $quote['billing'], 'access' => $quote['access'], 'paused_by' => $user->id,
            ]);
            $this->events->record($subscription, CustomerSubscriptionEvent::PAUSED, CustomerSubscription::ACTIVE, $today, "{$quote['reason']} - {$this->terms($workspace, $quote)}", $user);

            return [$subscription, $quote];
        });

        ActivityLogService::record('updated', "Paused subscription {$subscription->number}, {$this->terms($workspace, $quote)}: {$quote['reason']}", $subscription, ['source' => 'api']);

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

        [$subscription, $passed] = DB::transaction(function () use ($workspace, $id, $user, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            if (! $subscription->isPaused()) {
                $this->refuse("{$subscription->number} is not paused.");
            }

            return [$subscription, $this->back($subscription, $today, $today, $user)];
        });

        ActivityLogService::record('updated', "Resumed subscription {$subscription->number}{$this->passed($passed)}", $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription->refresh());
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

            return [$subscription, $on, $this->back($subscription, $on, $today, null)];
        });

        if ($resumed !== null) {
            [$subscription, $on, $passed] = $resumed;

            ActivityLogService::record('updated', "Subscription {$subscription->number} resumed on {$this->day($workspace, $on)}, as expected{$this->passed($passed)}", $subscription, ['source' => 'system']);
        }

        return $resumed !== null;
    }

    /**
     * Active again from $on, inside the transaction holding it: its pause
     * ended then, and - its billing stopped - its periods begun while it was
     * paused kept as not billed, so its next invoice is the one it will
     * make. One kept as it began on $on or after - before it was resumed
     * that day - is billed after all. Returns how many were not billed.
     */
    private function back(CustomerSubscription $subscription, string $on, string $today, ?User $user): int
    {
        $pause = $subscription->pause;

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

        $passed = $pause->stopsBilling() ? $this->periods->countPaused($subscription, $pause->paused_on->toDateString(), $on) : 0;

        $this->events->record($subscription, CustomerSubscriptionEvent::RESUMED, CustomerSubscription::PAUSED, $on, $passed > 0 ? "Not billed while it was paused: {$this->count($passed)}." : null, $user);

        return $passed;
    }

    /**
     * What $data does: from today, why, its billing and service access
     * meanwhile, the day it is expected to resume - and what it means for
     * its invoices: a period begun before still billed, those beginning
     * while it is paused not billed, its next invoice once it resumes - or,
     * its billing continued, its next as before. Refused as things are.
     */
    private function quote(Workspace $workspace, CustomerSubscription $subscription, array $data, string $today): array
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
        $stop      = $data['billing'] === CustomerSubscriptionPause::STOP;

        $this->checkResumesOn($resumesOn, $today);

        // Its first period carries its partial days and one-time charges: it is never passed over.
        $first = $this->reckon->at($subscription, 0);
        $kept  = $this->periods->findBySequence($subscription, 0);

        $this->fail('billing', $stop && ($kept === null || $kept->status === CustomerSubscriptionPeriod::FAILED) && $first['starts_on'] >= $today
            ? "Its first billing period begins on {$this->day($workspace, $first['starts_on'])}, billed with its partial days and one-time charges: pause it once it has begun, or continue its billing meanwhile." : null);

        return [
            'paused_on'  => $today,
            'resumes_on' => $resumesOn,
            'reason'     => trim($data['reason']),
            'billing'    => $data['billing'],
            'access'     => $data['access'],
            ...$this->outlook($subscription, $today, $resumesOn, $stop),
        ];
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
        return 'its billing '.($quote['billing'] === CustomerSubscriptionPause::STOP ? 'stopped' : 'continued')
            .', its service access '.($quote['access'] === CustomerSubscriptionPause::SUSPEND ? 'suspended' : 'kept')
            .($quote['resumes_on'] === null ? ', to be resumed by hand' : ", to resume on {$this->day($workspace, $quote['resumes_on'])}");
    }

    private function passed(int $passed): string
    {
        return $passed > 0 ? " - {$this->count($passed)} not billed while it was paused" : '';
    }

    private function count(int $periods): string
    {
        return $periods === 1 ? '1 billing period' : "{$periods} billing periods";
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
