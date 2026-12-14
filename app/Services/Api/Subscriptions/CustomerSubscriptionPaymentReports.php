<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\CustomerSubscriptionPaymentReport;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionEventRepository;
use App\Repositories\User\CustomerSubscriptionPaymentReportRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Api\Sales\SalesPaymentService;
use App\Services\Documents\DocumentLinks;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A payment reported through a subscription invoice's link, as the business
 * answers it (Doc 20 Phase G3a), under Record Payments, while it waits and
 * its invoice has something to pay:
 *
 * - Record Payment: Sales' own payment, against the invoice - what reached
 *   the business, which may differ from the report - and the report recorded
 *   with it. Sales numbers and logs the receipt, and dunning follows it.
 * - Not Received: it never reached the business - a failed payment (20.26):
 *   why, in each of the invoice's subscriptions' history; its customer
 *   e-mailed why, with the link to pay. The invoice still owes, so dunning
 *   goes on; the customer may report again.
 */
class CustomerSubscriptionPaymentReports
{
    use RefusesConflicts;

    public function __construct(
        protected CustomerSubscriptionPaymentReportRepository $reports,
        protected CustomerSubscriptionEventRepository $events,
        protected CustomerSubscriptionPaymentLink $paymentLink,
        protected CustomerSubscriptionPaymentMail $mail,
        protected SalesPaymentService $salesPayments,
        protected DocumentLinks $documentLinks,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /** $data as RecordReportedPaymentRequest takes it - Sales' Record Payment's. */
    public function record(Workspace $workspace, User $user, int $id, array $data): array
    {
        return DB::transaction(function () use ($workspace, $user, $id, $data): array {
            $report = $this->waiting($workspace, $id);

            $payment = $this->salesPayments->record($workspace, $report->sales_document_id, $user, $data);

            $this->reports->update($report, ['status' => CustomerSubscriptionPaymentReport::RECORDED, 'sales_payment_id' => $payment->id, 'handled_by' => $user->id, 'handled_at' => now()]);

            ActivityLogService::record('updated', "Recorded payment {$payment->number} for invoice {$report->invoice->number} as {$this->customer($report)} reported it through its link", $report->invoice, ['source' => 'api']);

            return [$report, $payment];
        });
    }

    /** Not Received: $reason is why, as its customer is told. Returns the report, and whether its customer was e-mailed. */
    public function notReceived(Workspace $workspace, User $user, int $id, string $reason): array
    {
        $report = DB::transaction(function () use ($workspace, $user, $id, $reason): CustomerSubscriptionPaymentReport {
            $report  = $this->waiting($workspace, $id);
            $invoice = $report->invoice;
            $today   = $this->calendar->today($workspace)->toDateString();

            $this->reports->update($report, ['status' => CustomerSubscriptionPaymentReport::NOT_RECEIVED, 'reason' => $reason, 'handled_by' => $user->id, 'handled_at' => now()]);

            $note = "{$this->customer($report)} reported paying invoice {$invoice->number} on {$this->mail->day($workspace, $report->created_at->setTimezone($this->calendar->timezone($workspace))->toDateString())}"
                ." - {$this->mail->money($report->currency, $report->amount)} on {$this->mail->day($workspace, $report->paid_on->toDateString())}, into {$report->into()}"
                .($report->reference ? ", reference {$report->reference}" : '')." - but it did not reach us: {$reason}";

            foreach ($this->reports->subscriptionsOf($invoice) as $subscription) {
                $this->events->record($subscription, CustomerSubscriptionEvent::PAYMENT_FAILED, $subscription->status, $today, $note, $user);
            }

            ActivityLogService::record('updated', "Marked the payment {$this->customer($report)} reported for invoice {$invoice->number} as not received: {$reason}", $invoice, ['source' => 'api']);

            return $report;
        });

        return [$report, $this->tell($workspace, $user, $report)];
    }

    /** Report $id, locked, while it waits and its invoice - at the user's locations - has something to pay. */
    private function waiting(Workspace $workspace, int $id): CustomerSubscriptionPaymentReport
    {
        $report  = $this->reports->findFor($workspace, $id) ?? abort(404, 'Payment report not found.');
        $invoice = $report->invoice;

        if ($invoice->location_id && ! $this->access->usesLocation($invoice->location_id)) {
            abort(404, 'Payment report not found.');
        }

        if ($report->status !== CustomerSubscriptionPaymentReport::REPORTED) {
            $this->refuse($report->status === CustomerSubscriptionPaymentReport::RECORDED
                ? "The payment reported for invoice {$invoice->number} is recorded already."
                : "The payment reported for invoice {$invoice->number} is marked not received already.");
        }

        if (! $this->paymentLink->payable($invoice)) {
            $this->refuse("Invoice {$invoice->number} has nothing left to pay.");
        }

        return $report;
    }

    /** Its customer e-mailed - or, without an address, logged as not told. */
    private function tell(Workspace $workspace, User $user, CustomerSubscriptionPaymentReport $report): bool
    {
        $invoice  = $report->invoice;
        $customer = $this->customer($report);

        try {
            $told = $this->mail->notReceived($workspace, $invoice, $report, $this->documentLinks->url($this->documentLinks->ensure($workspace, $invoice, $user)));
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        ActivityLogService::record('updated', $told
            ? "E-mailed {$customer} that their payment for invoice {$invoice->number} has not reached us"
            : "Could not tell {$customer} that their payment for invoice {$invoice->number} has not reached us: they have no e-mail address", $invoice, ['source' => 'api']);

        return $told;
    }

    private function customer(CustomerSubscriptionPaymentReport $report): string
    {
        return $report->invoice->contact?->name ?? 'The customer';
    }
}
