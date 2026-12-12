<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange as Change;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionChangeRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An active subscription moved to another plan (Doc 20 section 20.18 -
 * Phase E3a), under Change Plans - one in its trial too, at once. What it
 * comes to is worked out by CustomerSubscriptionPlanChangeQuote, shown first
 * (preview) and again as it is made, in one transaction holding it. It stays
 * the same subscription, its number kept: a plan change is one of its changes
 * (kind plan), numbered with them, one at a time waiting, and cancelled as
 * they are until its day (CustomerSubscriptionChanges).
 *
 * - today: its lines let go and the new plan's taken, its plan and version
 *   those it took; prorated as its policy says - the old plan's days from
 *   today credited on a credit note of the period's invoice, the new plan's
 *   charged on an invoice of their own at once ("SUB-00001/Change 2") or on
 *   its next invoice;
 * - on a day chosen: made by the schedule as that day begins, before that
 *   day's invoices (run) - worked out then, credited as whoever scheduled it;
 *   what could not be credited or invoiced then is said on it. Its periods
 *   before that day are invoiced first; one missed is made, from its day,
 *   as a later period is invoiced, its charges on that invoice (makeDue).
 *   A period after its day is not invoiced ahead before it is made.
 * - at its next renewal: made as that period starts, before its invoice
 *   (CustomerSubscriptionChanges::applyDue), or by the schedule on its day.
 *
 * Each is kept with the plans it left and took, whether it bills more or
 * less, why, the customer's confirmation, who made it, in its history, and
 * logged.
 */
class CustomerSubscriptionPlanChanges
{
    use RefusesConflicts;

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionChangeRepository $changeRows,
        protected CustomerSubscriptionSettingRepository $settings,
        protected CustomerSubscriptionPlanChangeQuote $quotes,
        protected CustomerSubscriptionChanges $changes,
        protected CustomerSubscriptionCancellationCredit $credits,
        protected CustomerSubscriptionPeriods $reckon,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /**
     * What its plan change starts from: the plans it may move to, whether a
     * plan change needs the customer's confirmation, and the business's today.
     *
     * @return array{plans: \Illuminate\Support\Collection, confirmation: bool, today: string}
     */
    public function options(Workspace $workspace, int $id): array
    {
        $subscription = $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        return [
            'plans'        => $this->subscriptions->plansToChangeTo($workspace, $subscription),
            'confirmation' => (bool) $this->settings->forWorkspace($workspace)->plan_change_confirmation,
            'today'        => $this->today($workspace),
        ];
    }

    /** What $data would come to: nothing kept. */
    public function preview(Workspace $workspace, int $id, User $user, array $data): array
    {
        $subscription = $this->subscriptions->forChanging($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        $this->changes->check($workspace, $subscription);

        // A preview changes nothing: no entry - nor LogApiWriteActivity's generic one for its POST.
        ActivityLogService::skipForThisRequest();

        return $this->quotes->quote($workspace, $subscription, $user, $data, $this->today($workspace), $this->changeRows->nextNumberOf($subscription));
    }

    /**
     * $data made: today - billed as it says - or scheduled for a day chosen
     * or its next renewal. Returns the subscription and its change.
     *
     * @return array{0: CustomerSubscription, 1: Change}
     */
    public function make(Workspace $workspace, int $id, User $user, array $data): array
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        $today = $this->today($workspace);

        [$subscription, $change, $billed] = DB::transaction(function () use ($workspace, $id, $user, $data, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            $this->changes->check($workspace, $subscription);

            $quote  = $this->quotes->quote($workspace, $subscription, $user, $data, $today, $this->changeRows->nextNumberOf($subscription));
            $now    = $quote['effective'] === Change::NOW;
            $change = $this->changeRows->create($subscription, [
                'number'            => $quote['number'],
                'kind'              => Change::KIND_PLAN,
                'status'            => $now ? Change::APPLIED : Change::SCHEDULED,
                'effective'         => $quote['effective'],
                'effective_on'      => $quote['effective_on'],
                'proration'         => $subscription->proration,
                'from_plan_id'      => $quote['from_plan']['id'],
                'from_plan_version' => $quote['from_plan']['version'],
                'to_plan_id'        => $quote['to_plan']['id'],
                'to_plan_version'   => $quote['to_plan']['version'],
                'direction'         => $quote['direction'],
                'from_amount'       => $quote['from_amount'],
                'to_amount'         => $quote['amount'],
                'lines'             => $quote['lines'],
                'period_starts_on'  => $quote['period']['starts_on'] ?? null,
                'period_ends_on'    => $quote['period']['ends_on'] ?? null,
                'days'              => $quote['period']['days'] ?? null,
                'of_days'           => $quote['period']['of_days'] ?? null,
                'adjustments'       => $quote['adjustments'],
                'charge_amount'     => $quote['charge_amount'],
                'credit_amount'     => $quote['credit_amount'],
                'note'              => trim((string) $data['reason']),
                'confirmed'         => $quote['confirmed'],
                'confirmation'      => $quote['confirmation'],
                'made_by'           => $user->id,
                'applied_at'        => $now ? now() : null,
            ]);

            if (! $now) {
                return [$subscription, $change, null];
            }

            $this->changes->apply($subscription, $change, $user);

            $billed = null;

            if ($quote['charges'] === 'now') {
                [$billed, $why] = $this->changes->invoiceCharges($workspace, $subscription, $change, $quote['until'], $today, $user);

                if ($billed === null) {
                    $this->refuse("Its charges are invoiced at once, and their invoice could not be made: {$why}");
                }
            }

            if ($quote['credit'] !== null) {
                $this->credit($workspace, $subscription, $change, $quote['credit'], $today, $user);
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
     * The schedule's, before its invoices: each plan change whose day has
     * come made - once its subscription's periods before that day are
     * invoiced. Returns how many were made.
     */
    public function run(Workspace $workspace, string $today): int
    {
        $done = 0;

        foreach ($this->changeRows->planChangesDue($workspace, $today) as $id) {
            try {
                $done += $this->makeOnDay($workspace, $id, $today) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $done;
    }

    /**
     * Inside the transaction holding $subscription, as its period $at is to
     * be invoiced: its plan change whose day came before that period - kept
     * waiting while an earlier period was invoiced - made from its day, its
     * charges on that period's invoice.
     */
    public function makeDue(Workspace $workspace, CustomerSubscription $subscription, array $at, string $today): void
    {
        $change = $this->changeRows->scheduledOf($subscription);
        $on     = $change?->effective_on->toDateString();

        if ($change === null || ! $change->isPlanChange() || $on >= $at['starts_on'] || $on > $today) {
            return;
        }

        $this->takeEffect($workspace, $subscription, $change, $today, false);

        ActivityLogService::record('updated', $this->described($workspace, $subscription, $change->refresh(), 'as it caught up'), $subscription, ['source' => 'system']);
    }

    /**
     * Refused while a plan change waits for a day still to come before its
     * next period, from $startsOn: that period is invoiced once it is made.
     */
    public function checkAhead(Workspace $workspace, CustomerSubscription $subscription, string $startsOn, string $today): void
    {
        $change = $this->changeRows->scheduledOf($subscription);
        $on     = $change?->effective_on->toDateString();

        if ($change !== null && $change->isPlanChange() && $on > $today && $on < $startsOn) {
            $this->refuse("{$subscription->number} changes plan on {$this->day($workspace, $on)}: its period from {$this->day($workspace, $startsOn)} is invoiced once it has.");
        }
    }

    /** Its plan change made on its day, by the schedule - not while a period before that day is still to be invoiced. */
    private function makeOnDay(Workspace $workspace, int $id, string $today): bool
    {
        $made = DB::transaction(function () use ($workspace, $id, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $change       = $subscription === null ? null : $this->changeRows->scheduledOf($subscription);
            $on           = $change?->effective_on->toDateString();

            if ($change === null || ! $change->isPlanChange() || $on > $today || ! $subscription->onSchedule()) {
                return null;
            }

            // Its periods before its day are invoiced first - one failed waits to be tried again.
            if ($subscription->next_invoice_date && $this->reckon->next($subscription)['starts_on'] < $on) {
                return null;
            }

            return [$subscription, $change, $this->takeEffect($workspace, $subscription, $change, $today, true)];
        });

        if ($made === null) {
            return false;
        }

        [$subscription, $change, $billed] = $made;

        if ($billed !== null) {
            $this->reckon->sent($workspace, [$billed->load('subscription.contact')], null);
        }

        ActivityLogService::record('updated', $this->described($workspace, $subscription, $change->refresh(), 'as scheduled'), $subscription, ['source' => 'system']);

        return true;
    }

    /**
     * $change made on its day, inside the transaction holding $subscription:
     * what it credits and charges worked out from that day - credited as
     * whoever scheduled it - then its lines and plan changed. $alone: on its
     * day, its charges invoiced at once where its plan charges immediately;
     * else (catching up) on the invoice being made. What could not be done
     * is said on it. Returns its charges' own invoice's row, made now.
     */
    private function takeEffect(Workspace $workspace, CustomerSubscription $subscription, Change $change, string $today, bool $alone): ?CustomerSubscriptionPeriod
    {
        $billed = $this->quotes->onDay($workspace, $subscription, $change);
        $user   = $change->maker;
        $credit = $user === null ? null : $billed['credit'];
        $notes  = array_values(array_filter([
            $billed['credit'] !== null && $user === null ? 'Its days on its old plan were not credited: whoever scheduled it is no longer here.' : null,
            $billed['credit_why'],
        ]));

        $this->changeRows->update($change, [
            'period_starts_on' => $billed['period']['starts_on'] ?? null,
            'period_ends_on'   => $billed['period']['ends_on'] ?? null,
            'days'             => $billed['period']['days'] ?? null,
            'of_days'          => $billed['period']['of_days'] ?? null,
            'adjustments'      => array_values(array_filter($billed['adjustments'], fn (array $row) => $credit !== null || $row['kind'] !== Change::CREDIT)),
            'charge_amount'    => $billed['charge_amount'],
            'credit_amount'    => $credit === null ? '0.00' : $billed['credit_amount'],
        ]);

        $this->changes->apply($subscription, $change);
        $this->changeRows->update($change, ['status' => Change::APPLIED, 'applied_at' => now()]);

        $invoiced = null;

        if ($alone && $billed['charges'] === 'now') {
            [$invoiced, $why] = $this->changes->invoiceCharges($workspace, $subscription, $change, $billed['until'], $today, null);
            $notes[]          = $invoiced === null ? "Its charges wait for its next invoice: they could not be invoiced at once - {$why}" : null;
        }

        if ($credit !== null) {
            $this->credit($workspace, $subscription, $change, $credit, $today, $user);
        }

        $notes = array_values(array_filter($notes));

        if ($notes !== []) {
            $this->changeRows->update($change, ['billing_note' => mb_substr(implode(' ', $notes), 0, 500)]);
        }

        return $invoiced;
    }

    /** The old plan's days credited on a credit note of the period's invoice, issued at once as $user. */
    private function credit(Workspace $workspace, CustomerSubscription $subscription, Change $change, array $credit, string $today, User $user): void
    {
        $note = $this->credits->issue(
            $workspace,
            $credit,
            $today,
            $user,
            "Subscription {$subscription->number}, change {$change->number}: moved from {$change->fromPlan?->name} to {$change->toPlan?->name}.",
            "Made by Subscriptions for {$subscription->number}'s plan change {$change->number}, its days on {$change->fromPlan?->name} from {$this->day($workspace, $change->effective_on->toDateString())} credited: {$change->days} of {$change->of_days} days.",
        );

        $this->changeRows->update($change, ['credit_note_id' => $note->id]);
    }

    /** "Moved subscription SUB-00001 from Starter to Growth (change 2), an upgrade - USD 12.90 charged at once, USD 6.45 credited." */
    private function described(Workspace $workspace, CustomerSubscription $subscription, Change $change, ?string $how = null): string
    {
        $money = fn ($amount) => "{$subscription->currency} ".number_format((float) $amount, 2);
        $plans = "from {$change->fromPlan?->name} to {$change->toPlan?->name} (change {$change->number})";

        if ($change->isScheduled()) {
            return "Scheduled moving subscription {$subscription->number} {$plans} for {$this->day($workspace, $change->effective_on->toDateString())}";
        }

        $billed = array_filter([
            (float) $change->charge_amount > 0 ? $money($change->charge_amount).($change->billed_period_id ? ' charged at once' : ' to its next invoice') : null,
            $change->credit_note_id ? $money($change->credit_amount).' credited' : null,
        ]);
        $direction = [Change::UPGRADE => 'an upgrade', Change::DOWNGRADE => 'a downgrade'][$change->direction] ?? 'billing the same';
        $made      = "Moved subscription {$subscription->number} {$plans}".($how ? " {$how} on {$this->day($workspace, $change->effective_on->toDateString())}" : '').", {$direction}".($billed ? ' - '.implode(', ', $billed) : '');

        return $change->billing_note ? "{$made}. {$change->billing_note}" : $made;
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
