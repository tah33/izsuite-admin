<?php

namespace App\Services\Api\Subscriptions;

use App\Enums\SalesDocumentStatus;
use App\Exceptions\SubscriptionInvoiceRefused;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\CustomerSubscriptionSetting;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Repositories\User\WorkspaceRepository;
use App\Services\Api\Sales\DocumentEmailService;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\BusinessStatus;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Recurring invoices made on schedule (Doc 20 sections 20.12 and 20.13 -
 * Phase C1). Hourly, each business is seen by its own today: each active
 * subscription whose next invoice is due has its billing periods invoiced in
 * turn, as many as have come - a period missed (its day passed while the
 * schedule could not run, the app was off or the business shut) is made as
 * Settings → Customer Subscriptions' catch-up rule says, and marked late.
 *
 * - One period, one row, unique by its subscription and number: run again,
 *   or retried, the schedule never makes a second invoice for it (20.39).
 * - Each is made in one transaction holding its subscription, so the
 *   schedule and someone invoicing it by hand never bill it at once, and
 *   one that fails keeps nothing but the period's note of why (20.13): it
 *   is tried again on the next run.
 * - Made as its subscription says - a draft for review, issued, or issued
 *   and e-mailed to its customer (the e-mail queued once it is issued) - by
 *   the schedule (System in the Activity Log) or, under Generate Invoices,
 *   by hand: the next period now, whatever its day, or a period again whose
 *   draft was deleted or whose invoice was voided.
 * - Nothing is made while Subscriptions is off, or the business is shut or
 *   read-only (20.38); its periods are made, late, once it is not.
 */
class CustomerSubscriptionBilling
{
    use RefusesConflicts;

    public const GENERATE = 'subscriptions.invoices.generate';

    /** At most this many of one subscription's periods a run: a long-missed daily plan catches up over several. */
    private const MOST_A_RUN = 31;

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerSubscriptionSettingRepository $settings,
        protected WorkspaceRepository $workspaces,
        protected CustomerSubscriptionSchedule $schedule,
        protected CustomerSubscriptionInvoicing $invoicing,
        protected DocumentEmailService $emails,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /** The schedule's run: every business's due periods invoiced. Returns how many periods it billed. */
    public function run(): int
    {
        $billed = 0;

        // The furthest-ahead today any business has: its own timezone decides which are due.
        foreach ($this->subscriptions->billableWorkspaceIds(now()->addDay()->toDateString()) as $id) {
            $workspace = $this->workspaces->find($id);

            if (! $workspace || ! $this->bills($workspace)) {
                continue;
            }

            $today = $this->today($workspace);

            foreach ($this->subscriptions->dueIn($workspace, $today) as $subscriptionId) {
                // One subscription's trouble - a failed invoice is kept on its period - never stops the others'.
                try {
                    $billed += $this->catchUp($workspace, $subscriptionId, $today);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $billed;
    }

    /** The Recurring Invoices page, at the user's locations. */
    public function list(Workspace $workspace, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->periods->paginateFor($workspace, $filters, $perPage, $this->access->locations());
    }

    /** Subscription $id's periods, the latest first. */
    public function periodsOf(Workspace $workspace, int $id, int $perPage): LengthAwarePaginator
    {
        return $this->periods->paginateOf($this->find($workspace, $id), $perPage);
    }

    /**
     * Under Generate Invoices: $id's next period invoiced now - due, failed
     * before, or ahead of its day - as the schedule would; late when its day
     * has passed.
     */
    public function invoiceNow(Workspace $workspace, User $user, int $id): CustomerSubscriptionPeriod
    {
        $subscription = $this->find($workspace, $id);

        if ($subscription->status !== CustomerSubscription::ACTIVE) {
            $this->refuse("{$subscription->number} is a draft: it is invoiced once it is active.");
        }

        $this->checkBills($workspace);

        $period = $this->next($workspace, $subscription->id, $this->today($workspace), $user, true);

        if ($period?->status === CustomerSubscriptionPeriod::FAILED) {
            $this->refuse("Its invoice could not be made: {$period->note}");
        }

        return $this->periods->loadShown($period ?? $this->refuse("{$subscription->number} has no period to invoice."));
    }

    /**
     * Under Generate Invoices: period $id invoiced again - its draft deleted
     * in Sales, or its invoice voided - as its subscription says. An
     * authorised adjustment (20.39): its earlier invoice, if any, stays void.
     */
    public function invoiceAgain(Workspace $workspace, User $user, int $id): CustomerSubscriptionPeriod
    {
        $period = $this->periods->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Billing period not found.');

        $this->checkBills($workspace);

        $period = DB::transaction(function () use ($workspace, $user, $period) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $period->customer_subscription_id);
            $period       = $this->periods->findBySequence($subscription, $period->sequence);
            $invoice      = $period->invoice;

            if ($period->status !== CustomerSubscriptionPeriod::INVOICED || ($invoice && $invoice->status !== SalesDocumentStatus::Void)) {
                $this->refuse(match (true) {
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

        return $this->periods->loadShown($this->sent($workspace, $period, 'Invoiced again'));
    }

    /** Whether the schedule makes $workspace's invoices: Subscriptions on, and the business neither shut nor read-only. */
    private function bills(Workspace $workspace): bool
    {
        return WorkspaceApps::for($workspace)->has('subscriptions')
            && ! BusinessStatus::isShut((string) $workspace->status)
            && ! BusinessStatus::isReadOnly((string) $workspace->status);
    }

    private function checkBills(Workspace $workspace): void
    {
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

            $billed++;
        }

        return $billed;
    }

    /**
     * $subscriptionId's next period invoiced - once its day has come by
     * $today, or at once when $now (by hand). Null: not active, or nothing
     * due. A failure keeps the period, failed, with why.
     */
    private function next(Workspace $workspace, int $subscriptionId, string $today, ?User $user, bool $now): ?CustomerSubscriptionPeriod
    {
        $at = null;

        try {
            $period = DB::transaction(function () use ($workspace, $subscriptionId, $today, $user, $now, &$at) {
                $subscription = $this->subscriptions->lockForBilling($workspace, $subscriptionId);

                if ($subscription?->status !== CustomerSubscription::ACTIVE || ! $subscription->next_invoice_date) {
                    return null;
                }

                $at = $this->periodAt($subscription, $this->nextSequence($subscription));

                if (! $now && $at['bill_on'] > $today) {
                    return null;
                }

                $period = $this->make($workspace, $subscription, $at, $today, $user);

                $this->subscriptions->update($subscription, [
                    'next_invoice_date' => $this->schedule->invoiceDate($subscription->anchor_date->toDateString(), $subscription->interval_count, $subscription->interval_unit, $subscription->timing, $at['sequence'] + 1)->toDateString(),
                ]);

                return $period;
            });
        } catch (Throwable $e) {
            if ($at === null) {
                throw $e;
            }

            return $this->failed($workspace, $subscriptionId, $at, $e, $user);
        }

        return $period ? $this->sent($workspace, $period, null) : null;
    }

    /** The period after its last one invoiced - its failed one tried again - from 0. */
    private function nextSequence(CustomerSubscription $subscription): int
    {
        $last = $this->periods->latestOf($subscription);

        return match (true) {
            $last === null                                       => 0,
            $last->status === CustomerSubscriptionPeriod::FAILED => $last->sequence,
            default                                              => $last->sequence + 1,
        };
    }

    /** @return array{sequence: int, starts_on: string, ends_on: string, bill_on: string} */
    private function periodAt(CustomerSubscription $subscription, int $sequence): array
    {
        [$anchor, $count, $unit] = [$subscription->anchor_date->toDateString(), $subscription->interval_count, $subscription->interval_unit];

        return [
            'sequence'  => $sequence,
            'starts_on' => $this->schedule->periodStart($anchor, $count, $unit, $sequence)->toDateString(),
            'ends_on'   => $this->schedule->periodStart($anchor, $count, $unit, $sequence + 1)->subDay()->toDateString(),
            'bill_on'   => $this->schedule->invoiceDate($anchor, $count, $unit, $subscription->timing, $sequence)->toDateString(),
        ];
    }

    /**
     * Period $at kept and invoiced, inside the transaction holding its
     * subscription. Late when its day passed after the subscription was
     * activated - one due before it is billed as it is activated, not missed
     * - and then made as the catch-up rule says.
     */
    private function make(Workspace $workspace, CustomerSubscription $subscription, array $at, string $today, ?User $user): CustomerSubscriptionPeriod
    {
        $late   = $at['bill_on'] < $today && $at['bill_on'] >= $this->activatedOn($workspace, $subscription);
        $draft  = $subscription->invoice_method === CustomerSubscription::INVOICE_DRAFT
            || ($late && $this->settings->forWorkspace($workspace)->missed_invoices === CustomerSubscriptionSetting::MISSED_DRAFT);
        $kept   = $this->periods->findBySequence($subscription, $at['sequence']);
        $period = $this->periods->save($subscription, $at['sequence'], [
            ...$at,
            'status'            => CustomerSubscriptionPeriod::INVOICED,
            'sales_document_id' => null,
            'invoiced_on'       => $today,
            'late'              => $late,
            'sent_as'           => null,
            'note'              => null,
            'attempts'          => ($kept?->attempts ?? 0) + 1,
            'made_by'           => $user?->id,
        ]);

        $invoice = $this->invoicing->make($workspace, $subscription, $period, $today, ! $draft, $user);

        return $this->periods->update($period, $invoice
            ? [
                'sales_document_id' => $invoice->id,
                'sent_as'           => $draft ? CustomerSubscriptionPeriod::SENT_DRAFT : CustomerSubscriptionPeriod::SENT_ISSUED,
                'note'              => $draft && $late && $subscription->invoice_method !== CustomerSubscription::INVOICE_DRAFT ? 'Made as a draft for review: its day was missed.' : null,
            ]
            : ['status' => CustomerSubscriptionPeriod::NOTHING, 'note' => 'Nothing to bill: its lines are billed by their usage.']);
    }

    /**
     * Once its transaction is over: an issued invoice e-mailed to its
     * customer where its subscription says so - its note saying why not,
     * when they have no address - and the period in the Activity Log.
     * $again: how a period invoiced again is told.
     */
    private function sent(Workspace $workspace, CustomerSubscriptionPeriod $period, ?string $again): CustomerSubscriptionPeriod
    {
        $subscription = $period->subscription;
        $invoice      = $period->invoice;
        $emailed      = null;

        if ($invoice && $period->sent_as === CustomerSubscriptionPeriod::SENT_ISSUED && $subscription->invoice_method === CustomerSubscription::INVOICE_ISSUE_EMAIL) {
            $queued = true;

            try {
                $emailed = $this->emails->sendAutomatically($workspace, $invoice);
            } catch (Throwable $e) {
                report($e);
                $queued = false;
            }

            $period = $this->periods->update($period, $emailed
                ? ['sent_as' => CustomerSubscriptionPeriod::SENT_EMAILED]
                : ['note' => $queued ? "Issued, not e-mailed: {$subscription->contact?->name} has no e-mail address." : 'Issued, but its e-mail could not be queued: e-mail it from its page in Sales.']);
        }

        $what = "{$this->invoicing->reference($subscription, $period)} ({$this->invoicing->days($workspace, $period)})";

        ActivityLogService::record($invoice ? 'created' : 'updated', match (true) {
            $invoice === null       => "Nothing to bill for subscription {$what}: its lines are billed by their usage",
            $invoice->isDraft()     => ($again ? "{$again}: m" : 'M')."ade a draft invoice for subscription {$what}, for review",
            default                 => ($again ? "{$again}: i" : 'I')."ssued invoice {$invoice->number} for subscription {$what}".($emailed ? " and e-mailed it to {$emailed}" : ''),
        }.($period->late ? ' - its day was missed' : ''), $invoice ?? $subscription, ['source' => $period->made_by ? 'api' : 'system']);

        return $period;
    }

    /**
     * Period $at kept as failed, with why - outside the transaction that
     * failed, which kept nothing - and in the Activity Log the first time,
     * or when why changes. One made meanwhile is left as it is.
     */
    private function failed(Workspace $workspace, int $subscriptionId, array $at, Throwable $e, ?User $user): ?CustomerSubscriptionPeriod
    {
        if (! $e instanceof SubscriptionInvoiceRefused) {
            report($e);
        }

        return DB::transaction(function () use ($workspace, $subscriptionId, $at, $e, $user) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $subscriptionId);
            $kept         = $this->periods->findBySequence($subscription, $at['sequence']);

            if ($kept && $kept->status !== CustomerSubscriptionPeriod::FAILED) {
                return $kept;
            }

            $why    = Str::limit($e instanceof SubscriptionInvoiceRefused ? $e->getMessage() : 'Something went wrong making its invoice. It is tried again on the schedule\'s next run.', 497);
            $period = $this->periods->save($subscription, $at['sequence'], [
                ...$at,
                'status'            => CustomerSubscriptionPeriod::FAILED,
                'sales_document_id' => null,
                'invoiced_on'       => null,
                'late'              => $at['bill_on'] < $this->today($workspace) && $at['bill_on'] >= $this->activatedOn($workspace, $subscription),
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

    /** The business's day $subscription was activated: a period due before it is billed as it is activated, not missed. */
    private function activatedOn(Workspace $workspace, CustomerSubscription $subscription): string
    {
        return $subscription->activated_at?->setTimezone($this->calendar->timezone($workspace))->toDateString() ?? '';
    }

    private function find(Workspace $workspace, int $id): CustomerSubscription
    {
        return $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');
    }

    private function today(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->toDateString();
    }
}
