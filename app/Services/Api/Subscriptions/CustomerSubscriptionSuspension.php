<?php

namespace App\Services\Api\Subscriptions;

use App\Mail\RecordMail;
use App\Models\User\CustomerSubscription;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\EmailSettingRepository;
use App\Services\Api\Documents\EmailSettingService;
use App\Services\Shared\ActivityLogService;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Dunning's rules on the hourly run (Doc 20 Phase G2b, 20.27), as Settings →
 * Customer Subscriptions sets them - both never at first, a business's to
 * choose:
 *
 * - Suspend After: a subscription Past Due so many days - from the day after
 *   its invoice's due day - is suspended: paused by the schedule, its
 *   billing stopped and its service access suspended, for the business to
 *   act on; a change waiting for its renewal cancelled, never to be made
 *   meanwhile. Reinstated once none of its invoices is overdue
 *   (CustomerSubscriptionStanding), billed from its next billing period.
 * - Cancel After: Past Due so many days - suspended, or paused by hand - it
 *   is cancelled at once, its unused days not credited: what it owes is its
 *   overdue invoices, left to Sales.
 *
 * Its customer is e-mailed as each happens, in the business's name; each is
 * in its history and the Activity Log.
 */
class CustomerSubscriptionSuspension
{
    public function __construct(
        protected CustomerSubscriptionPausing $pausing,
        protected CustomerSubscriptionCancellation $cancellation,
        protected EmailSettingRepository $emailSettings,
        protected EmailSettingService $emailSettingService,
    ) {}

    /** Suspended on $today, Past Due $days days: $invoice, its invoice overdue longest, unpaid. */
    public function suspend(Workspace $workspace, CustomerSubscription $subscription, SalesDocument $invoice, int $days, string $today): void
    {
        $reason  = $this->why($workspace, $invoice, $days);
        $dropped = $this->pausing->suspend($workspace, $subscription->id, $today, $reason);

        if ($dropped === null) {
            return;
        }

        ActivityLogService::record('updated', "Suspended subscription {$subscription->number}{$dropped}: {$reason}", $subscription, ['source' => 'system']);

        $this->tell($workspace, $subscription, 'suspended', "Your subscription {$subscription->number} is suspended",
            "is suspended from {$this->day($workspace, $today)}: {$this->owing($workspace, $invoice)} It is reinstated once your overdue invoices are paid.");
    }

    /** Cancelled on $today, Past Due $days days: $invoice, its invoice overdue longest, unpaid. */
    public function cancel(Workspace $workspace, CustomerSubscription $subscription, SalesDocument $invoice, int $days, string $today): void
    {
        $reason = $this->why($workspace, $invoice, $days);

        if (! $this->cancellation->cancelUnpaid($workspace, $subscription->id, $today, $reason)) {
            return;
        }

        ActivityLogService::record('updated', "Cancelled subscription {$subscription->number}: {$reason}", $subscription, ['source' => 'system']);

        $this->tell($workspace, $subscription, 'cancelled', "Your subscription {$subscription->number} is cancelled",
            "is cancelled from {$this->day($workspace, $today)}: {$this->owing($workspace, $invoice)} What is overdue is still due.");
    }

    /** Why, in its history and the Activity Log. */
    private function why(Workspace $workspace, SalesDocument $invoice, int $days): string
    {
        return "Past due {$days} days: invoice {$invoice->number}, due on {$this->day($workspace, substr((string) $invoice->due_date, 0, 10))}, is unpaid.";
    }

    /** What is owed, in its customer's notice. */
    private function owing(Workspace $workspace, SalesDocument $invoice): string
    {
        return "invoice {$invoice->number}, due on {$this->day($workspace, substr((string) $invoice->due_date, 0, 10))}, is unpaid - {$invoice->currency} ".number_format((float) $invoice->balance_due, 2).'.';
    }

    /** Its customer told it is $what, as trial notices are - logged either way; one mail's trouble never stops the run. */
    private function tell(Workspace $workspace, CustomerSubscription $subscription, string $what, string $subject, string $words): void
    {
        $contact = $subscription->contact;

        if (! filled($contact?->email)) {
            ActivityLogService::record('updated', "Could not tell {$contact?->name} that subscription {$subscription->number} is {$what}: they have no e-mail address", $subscription, ['source' => 'system']);

            return;
        }

        try {
            $setting = $this->emailSettings->forWorkspace($workspace);
            $sender  = $this->emailSettingService->senderName($workspace, $setting);

            Mail::to($contact->email)->queue(new RecordMail(
                $subject,
                "Dear {$contact->name},\n\nYour subscription {$subscription->number} to {$subscription->plan?->name} {$words}\n\n{$sender}",
                $sender,
                $this->emailSettingService->replyTo($workspace, $setting),
                [],
            ));
        } catch (Throwable $e) {
            report($e);

            return;
        }

        ActivityLogService::record('updated', "E-mailed {$contact->name} that subscription {$subscription->number} is {$what}", $subscription, ['source' => 'system']);
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
