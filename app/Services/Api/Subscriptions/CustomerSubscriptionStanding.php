<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionDunningRepository;
use App\Repositories\User\CustomerSubscriptionEventRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use Carbon\CarbonImmutable;

/**
 * Whether a subscription is Past Due (Doc 20 Phase G2a, 20.27): an active
 * subscription with an invoice overdue - issued, past its due day, with a
 * balance - is Past Due from the day after that day, shown as its status
 * while it stays active underneath: billed, renewed, changed, paused or
 * cancelled as an active one is. It is no longer once none of its invoices
 * is overdue - at once as its invoice is settled (InvoiceSettlement, as
 * eCommerce's orders follow theirs), or on the hourly run once one is
 * credited or voided - each change in its history and the Activity Log.
 */
class CustomerSubscriptionStanding
{
    public function __construct(
        protected CustomerSubscriptionDunningRepository $dunning,
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionEventRepository $events,
        protected BusinessCalendar $calendar,
    ) {}

    /** $invoice settled: each subscription Past Due it bills, no longer so once none of its invoices is overdue - by whoever settled it. */
    public function follow(SalesDocument $invoice): void
    {
        $subscriptions = $this->dunning->pastDueBilledOn($invoice);

        if ($subscriptions->isEmpty()) {
            return;
        }

        $workspace = $invoice->workspace;
        $today     = $this->calendar->today($workspace)->toDateString();

        foreach ($subscriptions as $subscription) {
            if (! $this->dunning->oldestOverdueOf($subscription, $today)) {
                $this->clear($workspace, $subscription, $today, auth()->user());
            }
        }
    }

    /** Past Due on $today: $invoice, its invoice overdue longest, past its due day. */
    public function markPastDue(Workspace $workspace, CustomerSubscription $subscription, SalesDocument $invoice, string $today): void
    {
        $due = $this->day($workspace, $invoice->due_date);

        $this->subscriptions->update($subscription, [
            'dunning'     => CustomerSubscription::PAST_DUE,
            'past_due_on' => CarbonImmutable::parse($invoice->due_date)->addDay()->toDateString(),
        ]);
        $this->events->record($subscription, CustomerSubscriptionEvent::PAST_DUE, CustomerSubscription::ACTIVE, $today, "Invoice {$invoice->number} is overdue: it was due on {$due}.", null);

        ActivityLogService::record('updated', "Subscription {$subscription->number} is past due: invoice {$invoice->number} was due on {$due}", $subscription, ['source' => 'system']);
    }

    /** No longer Past Due on $today: none of its invoices overdue - $user none for the hourly run's. */
    public function clear(Workspace $workspace, CustomerSubscription $subscription, string $today, ?User $user): void
    {
        $this->subscriptions->update($subscription, ['dunning' => null, 'past_due_on' => null]);
        $this->events->record($subscription, CustomerSubscriptionEvent::PAID_UP, null, $today, 'None of its invoices is overdue now.', $user);

        ActivityLogService::record('updated', "Subscription {$subscription->number} is no longer past due: none of its invoices is overdue", $subscription, ['source' => $user ? 'api' : 'system']);
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
