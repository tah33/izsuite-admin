<?php

namespace App\Services\Api\Subscriptions;

use App\Exceptions\SubscriptionInvoiceRefused;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange as Change;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionChangeRepository;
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
 */
class CustomerSubscriptionChanges
{
    use RefusesConflicts;

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionChangeRepository $changes,
        protected CustomerSubscriptionPeriodRepository $periods,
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

            $billed = $quote['charges'] === 'now' ? $this->invoiceNow($workspace, $subscription, $change, $quote, $today, $user) : null;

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

    /** Its change $changeId, waiting for its next renewal, cancelled. */
    public function cancel(Workspace $workspace, int $id, int $changeId, User $user): CustomerSubscription
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        [$subscription, $change] = DB::transaction(function () use ($workspace, $id, $changeId, $user) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $change       = $this->changes->lockOf($subscription, $changeId) ?? abort(404, 'Change not found.');

            if (! $change->isScheduled()) {
                $this->refuse("Change {$change->number} is not waiting for its renewal: it was ".($change->status === Change::APPLIED ? 'made' : 'cancelled').' already.');
            }

            return [$subscription, $this->changes->update($change, ['status' => Change::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $user->id])];
        });

        ActivityLogService::record('updated', "Cancelled change {$change->number} of subscription {$subscription->number}, which was to take effect on {$this->day($workspace, $change->effective_on->toDateString())}", $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /**
     * Inside a transaction holding $subscription, before its period $at is
     * invoiced: its change scheduled for that period's start applied - once
     * its day has come, or when the period is invoiced ahead ($now).
     */
    public function applyDue(Workspace $workspace, CustomerSubscription $subscription, array $at, string $today, bool $now): void
    {
        $change = $this->changes->scheduledOf($subscription);
        $on     = $change?->effective_on->toDateString();

        if ($change === null || $on > $at['starts_on'] || (! $now && $on > $today)) {
            return;
        }

        $this->apply($subscription, $change);
        $this->changes->update($change, ['status' => Change::APPLIED, 'applied_at' => now()]);

        ActivityLogService::record('updated', "Made change {$change->number} of subscription {$subscription->number} as its period began on {$this->day($workspace, $on)}", $subscription, ['source' => $now ? 'api' : 'system']);
    }

    /** Its lines as $change says - each its id kept, an add-on taken made, one let go removed - and what it then bills each period. */
    private function apply(CustomerSubscription $subscription, Change $change): void
    {
        $kept        = $subscription->lines->concat($subscription->addons)->keyBy('id');
        $lines       = $change->lines;
        $adjustments = $change->adjustments ?? [];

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

        $this->subscriptions->update($subscription, ['amount' => $amount, 'discount_amount' => $discount]);
    }

    /** Its charges on an invoice of their own, made now as its invoices are: "SUB-00001/Change 1". */
    private function invoiceNow(Workspace $workspace, CustomerSubscription $subscription, Change $change, array $quote, string $today, User $user): CustomerSubscriptionPeriod
    {
        $period = $this->periods->saveChange($subscription, [
            'starts_on'   => $today,
            'ends_on'     => $quote['until'],
            'bill_on'     => $today,
            'status'      => CustomerSubscriptionPeriod::INVOICED,
            'invoiced_on' => $today,
            'late'        => false,
            'attempts'    => 1,
            'made_by'     => $user->id,
        ]);
        $this->changes->update($change, ['billed_period_id' => $period->id]);

        $draft = $subscription->invoice_method === CustomerSubscription::INVOICE_DRAFT;

        try {
            $invoice = $this->invoicing->make($workspace, $subscription, $period, $today, ! $draft, $user);
        } catch (SubscriptionInvoiceRefused $e) {
            $this->refuse("Its charges are invoiced at once, and their invoice could not be made: {$e->getMessage()}");
        }

        return $this->reckon->finish($subscription, $period, $invoice, $draft);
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

    /** Refused unless it is active or in its trial, with no change waiting for its renewal. */
    private function check(Workspace $workspace, CustomerSubscription $subscription): void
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
            $this->refuse("{$subscription->number} has change {$waiting->number} waiting for {$this->day($workspace, $waiting->effective_on->toDateString())}: cancel it first, to make another.");
        }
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

    private function today(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->toDateString();
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
