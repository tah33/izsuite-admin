<?php

namespace App\Services\Api\Subscriptions;

use App\Exceptions\SubscriptionInvoiceRefused;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Services\Shared\WorkspaceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A pause's prorated adjustment (Doc 20 section 20.20's "Apply prorated
 * adjustment" - Phase E2c), on a plan that prorates (20.17: pausing and
 * resuming), its billing stopped while it is paused, as E2a's Stop:
 *
 * - as it is paused, billed in advance: the billing period it is paused in,
 *   invoiced, credited from that day on a credit note of its invoice, as a
 *   cancellation's unused days are (CustomerSubscriptionCancellationCredit),
 *   under Process Credits and Refunds - on the period's first day, invoiced
 *   that morning, the whole of it. Billed in arrears, nothing is credited:
 *   that period is billed as it ends for its days not paused
 *   (CustomerSubscriptionProration::keptDays()).
 * - as it resumes, the rest of the period it resumes in - from that day to
 *   its last - charged by its plan's proration: on an invoice of its own at
 *   once ("SUB-00001/Resumed"), or on its next period's invoice. Resumed on
 *   a period's first day, that period is billed whole as before; billed in
 *   arrears, within the period it was paused in, nothing more is charged.
 * - paused again before a charge waiting for its next invoice is billed, the
 *   charge stops the day before: nothing is credited of what is not billed.
 *
 * Its billing days stay where they are (E2b's term extended moves them).
 */
class CustomerSubscriptionPauseAdjustment
{
    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerSubscriptionCancellationCredit $credits,
        protected CustomerSubscriptionSchedule $schedule,
        protected CustomerSubscriptionProration $proration,
        protected CustomerSubscriptionInvoicing $invoicing,
        protected CustomerSubscriptionPeriods $reckon,
        protected WorkspaceAccess $access,
    ) {}

    /**
     * What it does, paused from $today, by $user, to resume on $resumesOn
     * (none: by hand): the credit made now, a charge waiting for its next
     * invoice cut short, the period billed in arrears for its days not
     * paused, and the charge as it resumes. Refused as things are, with why.
     *
     * @return array{credit: ?array, cut: ?array, kept: ?array, charge: ?array, charged: string}
     */
    public function quote(Workspace $workspace, CustomerSubscription $subscription, User $user, string $today, ?string $resumesOn): array
    {
        $this->fail(! in_array($subscription->proration, [CustomerPlan::PRORATE_IMMEDIATE, CustomerPlan::PRORATE_NEXT_INVOICE], true)
            ? 'Its plan does not charge or credit part of a billing period: stop its billing meanwhile, or extend its term.' : null);

        [$sequence, $start, $end, $own] = $this->schedule->periodAt($subscription, $today);

        $cut    = $this->cut($subscription, $sequence, $today);
        $credit = $cut === null ? $this->credit($subscription, $sequence, $start->toDateString(), $today) : null;

        if ($credit !== null && $credit['invoice'] === null) {
            $this->fail("{$credit['why']} Or stop its billing meanwhile.");
        }

        if ($credit !== null && $credit['lines'] !== [] && ! $this->access->allows($user, $workspace, CustomerSubscriptionChangeQuote::CREDITS)) {
            $this->fail('Crediting its days from today needs Process Credits and Refunds: stop its billing meanwhile instead.');
        }

        return [
            'credit'  => $credit,
            'cut'     => $cut,
            'kept'    => $this->kept($subscription, $sequence, $start->toDateString(), $end->toDateString(), $own, $today, $resumesOn),
            'charge'  => $resumesOn === null ? null : $this->charge($subscription, $today, $resumesOn),
            // How the charge is billed as it resumes: on an invoice of its own at once, or on its next invoice.
            'charged' => $subscription->proration,
        ];
    }

    /**
     * As $pause begins, inside the transaction holding it: a charge waiting
     * for its next invoice cut short, and the credit note of $quote's credit
     * issued, kept on it. Returns what its history and log add.
     */
    public function paused(Workspace $workspace, CustomerSubscription $subscription, CustomerSubscriptionPause $pause, array $quote, string $today, User $user): ?string
    {
        if ($quote['cut'] !== null) {
            $waiting = $quote['cut']['pause'];

            $this->subscriptions->updatePause($waiting, $quote['cut']['days'] > 0
                ? ['charge_until' => $quote['cut']['until'], 'charge_days' => $quote['cut']['days']]
                : ['charge_sequence' => null, 'charge_from' => null, 'charge_until' => null, 'charge_days' => null, 'charge_of_days' => null]);

            return $quote['cut']['days'] > 0
                ? "the charge waiting for its next invoice now ends on {$this->day($workspace, $quote['cut']['until'])}"
                : 'the charge waiting for its next invoice is dropped';
        }

        $credit = $quote['credit'];

        if ($credit === null || $credit['lines'] === []) {
            return null;
        }

        $note = $this->credits->issue(
            $workspace, $credit, $today, $user,
            "Subscription {$subscription->number} paused: its days from {$this->day($workspace, $today)}, {$credit['period']['days']} of {$credit['period']['of_days']}.",
            "Made by Subscriptions as {$subscription->number} was paused: {$pause->reason}",
        );

        $this->subscriptions->updatePause($pause, ['credit_note_id' => $note->id]);

        return "{$credit['period']['days']} of the {$credit['period']['of_days']} days of {$credit['period']['reference']} credited on {$note->number}";
    }

    /**
     * As $pause ends on $on, inside the transaction holding it: the rest of
     * the period it resumes in charged - on an invoice of its own at once
     * (made by $user, none: the schedule, on $today), or waiting for its
     * next invoice; one that cannot be made at once waits too, saying why.
     *
     * @return array{told: ?string, billed: ?CustomerSubscriptionPeriod}
     */
    public function resumed(Workspace $workspace, CustomerSubscription $subscription, CustomerSubscriptionPause $pause, string $on, string $today, ?User $user): array
    {
        $charge = $this->charge($subscription, $pause->paused_on->toDateString(), $on);

        if ($charge === null) {
            return ['told' => null, 'billed' => null];
        }

        $this->subscriptions->updatePause($pause, [
            'charge_sequence' => $charge['sequence'], 'charge_from' => $charge['from'], 'charge_until' => $charge['until'],
            'charge_days'     => $charge['days'], 'charge_of_days' => $charge['of_days'],
        ]);

        $what = "{$charge['days']} of the {$charge['of_days']} days of {$charge['reference']}, {$this->day($workspace, $charge['from'])} to {$this->day($workspace, $charge['until'])}, charged";

        if ($subscription->proration !== CustomerPlan::PRORATE_IMMEDIATE) {
            return ['told' => "{$what} on its next invoice", 'billed' => null];
        }

        [$billed, $why] = $this->invoiceNow($workspace, $subscription, $pause, $charge, $today, $user);

        return $billed === null
            ? ['told' => "{$what} on its next invoice - they could not be invoiced at once: {$why}", 'billed' => null]
            : ['told' => "{$what} on ".($billed->invoice?->number ?? 'a draft invoice for review')." ({$this->invoicing->reference($subscription, $billed)})", 'billed' => $billed];
    }

    /**
     * The charge as it resumed from a pause, waiting for its next invoice -
     * the latest - as its page shows it: its days and what they come to
     * before tax. None: none waits.
     *
     * @return array{reference: string, from: string, until: string, days: int, of_days: int, amount: string}|null
     */
    public function waiting(CustomerSubscription $subscription): ?array
    {
        $pause = $subscription->stoppedPauses->filter(fn (CustomerSubscriptionPause $pause) => $pause->chargeWaits())->last();

        return $pause === null ? null : [
            'reference' => "{$subscription->number}/".($pause->charge_sequence + 1),
            'from'      => $pause->charge_from->toDateString(),
            'until'     => $pause->charge_until->toDateString(),
            'days'      => $pause->charge_days,
            'of_days'   => $pause->charge_of_days,
            'amount'    => $this->proration->net($subscription, ['days' => $pause->charge_days, 'of_days' => $pause->charge_of_days]),
        ];
    }

    /**
     * The rest of the period it resumes in on $on, paused on $pausedOn,
     * charged as it resumes: its number, days, own days and what they come
     * to before tax. None: it resumes on a period's first day - billed whole
     * as before - or, billed in arrears, in the period it was paused in,
     * begun before - billed as it ends for its days not paused - or in one
     * invoiced already, ahead of its day; or nothing of it is prorated.
     *
     * @return array{sequence: int, reference: string, from: string, until: string, days: int, of_days: int, amount: string}|null
     */
    public function charge(CustomerSubscription $subscription, string $pausedOn, string $on): ?array
    {
        [$sequence, $start, $end, $own] = $this->schedule->periodAt($subscription, $on);
        $first = $start->toDateString();
        $row   = $this->periods->findBySequence($subscription, $sequence);

        // Billed in arrears, one begun before the pause is billed as it ends for its days not paused - not one kept as not billed by an earlier pause.
        if ($first >= $on
            || ($first < $pausedOn && $subscription->timing === CustomerPlan::IN_ARREARS && $row?->status !== CustomerSubscriptionPeriod::PAUSED)
            || ($first > $pausedOn && $row?->status === CustomerSubscriptionPeriod::INVOICED)) {
            return null;
        }

        $days = ['days' => min((int) CarbonImmutable::parse($on)->diffInDays($end) + 1, $own), 'of_days' => $own];

        if ($this->proration->amounts($subscription, $days) === []) {
            return null;
        }

        return [
            'sequence'  => $sequence,
            'reference' => "{$subscription->number}/".($sequence + 1),
            'from'      => $on,
            'until'     => $end->toDateString(),
            'days'      => $days['days'],
            'of_days'   => $own,
            'amount'    => $this->proration->net($subscription, $days),
        ];
    }

    /**
     * The credit of the period it is paused in, from $today: none billed in
     * arrears, nor where that period begins today and is not invoiced - it
     * is not billed, begun while it is paused.
     */
    private function credit(CustomerSubscription $subscription, int $sequence, string $start, string $today): ?array
    {
        if ($subscription->timing === CustomerPlan::IN_ARREARS) {
            return null;
        }

        if ($start === $today && $this->periods->findBySequence($subscription, $sequence)?->status !== CustomerSubscriptionPeriod::INVOICED) {
            return null;
        }

        return $this->credits->quote($subscription, $today, CustomerSubscriptionCancellationCredit::PAUSED);
    }

    /**
     * A charge as it resumed from an earlier pause, waiting for its next
     * invoice, that holds $today: it stops the day before - none left,
     * resumed today.
     *
     * @return array{pause: CustomerSubscriptionPause, until: string, days: int}|null
     */
    private function cut(CustomerSubscription $subscription, int $sequence, string $today): ?array
    {
        $waiting = $subscription->stoppedPauses
            ->filter(fn (CustomerSubscriptionPause $pause) => $pause->chargeWaits() && $pause->charge_sequence === $sequence && $pause->charge_from->toDateString() <= $today)
            ->last();

        if ($waiting === null) {
            return null;
        }

        $until = CarbonImmutable::parse($today)->subDay();

        return ['pause' => $waiting, 'until' => $until->toDateString(), 'days' => (int) $waiting->charge_from->diffInDays($until) + 1];
    }

    /**
     * Billed in arrears, the period it is paused in - begun before today -
     * billed as it ends for its days not paused: those before today, and,
     * resumed within it on its day, those from then.
     *
     * @return array{reference: string, ends_on: string, days: int, of_days: int}|null
     */
    private function kept(CustomerSubscription $subscription, int $sequence, string $start, string $end, int $own, string $today, ?string $resumesOn): ?array
    {
        if ($subscription->timing !== CustomerPlan::IN_ARREARS || $start >= $today) {
            return null;
        }

        $days = (int) CarbonImmutable::parse($start)->diffInDays(CarbonImmutable::parse($today))
            + ($resumesOn !== null && $resumesOn <= $end ? (int) CarbonImmutable::parse($resumesOn)->diffInDays(CarbonImmutable::parse($end)) + 1 : 0);

        return ['reference' => "{$subscription->number}/".($sequence + 1), 'ends_on' => $end, 'days' => min($days, $own), 'of_days' => $own];
    }

    /**
     * $charge on an invoice of its own, made now as its invoices are, in a
     * transaction of its own inside the one holding it - kept on $pause.
     * None, with why, when it cannot be made: nothing of it is kept.
     *
     * @return array{0: ?CustomerSubscriptionPeriod, 1: ?string}
     */
    private function invoiceNow(Workspace $workspace, CustomerSubscription $subscription, CustomerSubscriptionPause $pause, array $charge, string $today, ?User $user): array
    {
        try {
            return [DB::transaction(function () use ($workspace, $subscription, $pause, $charge, $today, $user) {
                $period = $this->periods->saveChange($subscription, [
                    'starts_on'   => $charge['from'],
                    'ends_on'     => $charge['until'],
                    'bill_on'     => $today,
                    'status'      => CustomerSubscriptionPeriod::INVOICED,
                    'invoiced_on' => $today,
                    'late'        => false,
                    'attempts'    => 1,
                    'made_by'     => $user?->id,
                ], CustomerSubscriptionPeriod::RESUME);

                $this->subscriptions->updatePause($pause, ['charge_period_id' => $period->id]);

                $draft = $subscription->invoice_method === CustomerSubscription::INVOICE_DRAFT;

                return $this->reckon->finish($subscription, $period, $this->invoicing->make($workspace, $subscription, $period, $today, ! $draft, $user), $draft);
            }), null];
        } catch (SubscriptionInvoiceRefused $e) {
            // Its own transaction undone: nothing of it is billed, and the charge waits for its next invoice.
            $this->subscriptions->updatePause($pause, ['charge_period_id' => null]);

            return [null, $e->getMessage()];
        }
    }

    /** Refused at billing with $message - none, nothing refused. */
    private function fail(?string $message): void
    {
        if ($message !== null) {
            throw ValidationException::withMessages(['billing' => $message]);
        }
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
