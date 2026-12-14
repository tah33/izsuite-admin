<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\SalesDocument;
use App\Models\User\SalesPayment;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionEventRepository;
use App\Repositories\User\CustomerSubscriptionPaymentReportRepository;
use App\Services\Documents\DocumentLinks;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use Throwable;

/**
 * A payment on a subscription's invoice reversed in Sales because it failed
 * - a cheque bounced, a transfer came back (Doc 20 Phase G3b, 20.26) - as a
 * payment reported and not received is in Phase G3a: why, in the history of
 * each subscription its invoice bills, its status as it was; the Activity
 * Log; its customer e-mailed why, with the link to pay. The reversal puts
 * its amount back on the invoice, so dunning goes on.
 *
 * SalesPaymentService::reverseFailed() calls it: record() within the
 * reversal, tell() once it is made.
 */
class CustomerSubscriptionFailedPayments
{
    public function __construct(
        protected CustomerSubscriptionPaymentReportRepository $reports,
        protected CustomerSubscriptionEventRepository $events,
        protected CustomerSubscriptionPaymentMail $mail,
        protected DocumentLinks $documentLinks,
        protected BusinessCalendar $calendar,
    ) {}

    /** Whether $payment may be reversed as failed: a payment, not a refund, on $invoice, which a subscription bills. */
    public function failable(SalesPayment $payment, SalesDocument $invoice): bool
    {
        return $payment->kind === SalesPayment::PAYMENT && $this->reports->billsSubscription($invoice);
    }

    /** Within its reversal: a failed payment in the history of each subscription $invoice bills - $reason is why. */
    public function record(Workspace $workspace, User $user, SalesPayment $payment, SalesDocument $invoice, string $reason): void
    {
        $today = $this->calendar->today($workspace)->toDateString();
        $note  = "Payment {$payment->number} for invoice {$invoice->number} - {$this->paid($workspace, $payment)} - failed and was reversed: {$reason}";

        foreach ($this->reports->subscriptionsOf($invoice) as $subscription) {
            $this->events->record($subscription, CustomerSubscriptionEvent::PAYMENT_FAILED, $subscription->status, $today, $note, $user);
        }
    }

    /**
     * Once it is reversed: logged as failed, and its customer e-mailed why,
     * with the link to pay what $invoice owes again - or, without an e-mail
     * address, logged as not told. Returns whether they were e-mailed.
     */
    public function tell(Workspace $workspace, User $user, SalesPayment $payment, SalesDocument $invoice, string $reason): bool
    {
        $customer = $invoice->contact?->name ?? 'The customer';

        ActivityLogService::record('updated', "Marked payment {$payment->number} for invoice {$invoice->number} as failed: {$reason}", $payment, ['source' => 'api']);

        try {
            $told = $this->mail->failed($workspace, $invoice, $this->paid($workspace, $payment), $payment->number, $reason, $this->documentLinks->url($this->documentLinks->ensure($workspace, $invoice, $user)));
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        ActivityLogService::record('updated', $told
            ? "E-mailed {$customer} that their payment {$payment->number} for invoice {$invoice->number} has failed"
            : "Could not tell {$customer} that their payment {$payment->number} for invoice {$invoice->number} has failed: they have no e-mail address", $invoice, ['source' => 'api']);

        return $told;
    }

    /** "USD 50.00 on 14 Dec 2026, reference CHQ-1" */
    private function paid(Workspace $workspace, SalesPayment $payment): string
    {
        return "{$this->mail->money($payment->account->currency, $payment->amount)} on {$this->mail->day($workspace, substr((string) $payment->payment_date, 0, 10))}"
            .($payment->reference ? ", reference {$payment->reference}" : '');
    }
}
