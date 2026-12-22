<?php

namespace App\Services\Api\Pos;

use App\Models\User\PosOrderPayment;
use App\Models\User\Workspace;
use App\Repositories\User\PosOrderRepository;
use App\Services\Api\Sales\InvoiceSettlement;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Api\Sales\SalesDocumentService;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Support\Facades\DB;

/**
 * Pending POS payments (Doc 18 section 18.16 - Phase D2): a sale's payment
 * by a method that waits to be confirmed - a card or mobile payment the
 * cashier cannot see arrive. It is the order's, but no customer payment yet,
 * and its sale waits for it (section 18.10).
 *
 * Whoever may confirm pending payments confirms each once, and the last one
 * completes the sale (PosSaleCompletion). Or declines it, saying why: the
 * sale still waits, for another payment or to be cancelled (PosWaitingSales,
 * PosSaleCancellation). Each is logged on the invoice.
 *
 * A sale completed before it waited for its payments still has them settled
 * as then: confirmed, one becomes a customer payment and pays the invoice;
 * declined, the invoice still owes it.
 */
class PosPendingPayments
{
    use RefusesConflicts;

    public function __construct(
        protected PosOrderRepository $orders,
        protected PosSaleCompletion $completion,
        protected InvoiceSettlement $settlement,
        protected SalesDocumentService $salesDocuments,
        protected WorkspaceAccess $access,
    ) {}

    public function confirm(Workspace $workspace, int $id): PosOrderPayment
    {
        $payment = $this->find($workspace, $id);
        $user    = $this->access->user();

        $completed = DB::transaction(function () use ($workspace, $payment, $user): bool {
            $order  = $this->orders->lock($payment->order);
            $locked = $this->orders->lockPayment($payment);

            $this->stillPending($locked);
            $this->orders->updatePayment($locked, ['status' => PosOrderPayment::COMPLETED, 'closed_by' => $user->id, 'closed_at' => now()]);

            if ($order->isWaiting()) {
                return $this->completion->completeIfPaid($workspace, $user, $order);
            }

            $invoice = $order->invoice;

            $this->completion->record($workspace, $user, $order, $locked, bcsub((string) $invoice->balance_due, (string) $locked->amount, 2), $this->salesDocuments->today($workspace));
            $this->settlement->settle($invoice);

            return false;
        });

        $payment = $this->find($workspace, $id);
        $order   = $payment->order;
        $payment->completedSale = $completed;

        ActivityLogService::record('updated', "Confirmed the {$payment->method_name} payment of {$order->currency} {$payment->amount} for {$order->number}".($completed ? ': the sale is completed' : ''), $order->invoice, ['source' => 'api']);

        return $payment;
    }

    public function decline(Workspace $workspace, int $id, string $reason): PosOrderPayment
    {
        $payment = $this->find($workspace, $id);
        $order   = $payment->order;

        DB::transaction(function () use ($payment, $order, $reason): void {
            // Its sale first, as confirming and cancelling lock it.
            $this->orders->lock($order);
            $this->stillPending($this->orders->lockPayment($payment));

            $this->orders->updatePayment($payment, ['status' => PosOrderPayment::DECLINED, 'decline_reason' => $reason, 'closed_by' => $this->access->user()->id, 'closed_at' => now()]);
        });

        ActivityLogService::record('updated', "Declined the {$payment->method_name} payment of {$order->currency} {$payment->amount} for {$order->number}: {$reason}", $order->invoice, ['source' => 'api']);

        return $payment;
    }

    /** One of the business's order payments, at a location the user may use - else as if there were none. */
    private function find(Workspace $workspace, int $id): PosOrderPayment
    {
        return $this->orders->findPayment($workspace, $id, $this->access->locations()) ?? abort(404, 'There is no such payment.');
    }

    private function stillPending(PosOrderPayment $payment): void
    {
        if (! $payment->isPending()) {
            $this->refuse(match ($payment->status) {
                PosOrderPayment::DECLINED => "This {$payment->method_name} payment was declined.",
                PosOrderPayment::RETURNED => "This {$payment->method_name} payment was given back: its sale was cancelled.",
                default                   => "This {$payment->method_name} payment was confirmed already.",
            });
        }
    }
}
