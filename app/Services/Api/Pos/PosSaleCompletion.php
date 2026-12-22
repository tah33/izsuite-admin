<?php

namespace App\Services\Api\Pos;

use App\Enums\SalesDocumentStatus;
use App\Models\User\PosOrder;
use App\Models\User\PosOrderPayment;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\Shared\RowLockRepository;
use App\Repositories\User\PosOrderRepository;
use App\Repositories\User\SalesDocumentRepository;
use App\Services\Api\Loyalty\LoyaltySales;
use App\Services\Api\Sales\InvoiceSettlement;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Api\Sales\SalesDocumentService;
use App\Services\User\Apps\WorkspaceApps;
use Carbon\CarbonImmutable;

/**
 * A sale that waited for its payment, completed (Doc 18 sections 18.10, 18.16
 * and 18.18): once none of its payments waits to be confirmed and nothing of
 * it is left to pay - inside the transaction that confirmed or took the last:
 *
 * - its invoice is issued, dated the day it is completed - due by its terms
 *   from then - and counts as a sale from then on;
 * - each payment becomes a customer payment into its account, dated that day,
 *   and settles the invoice;
 * - its loyalty points are given, and the order is completed.
 */
class PosSaleCompletion
{
    use RefusesConflicts;

    public function __construct(
        protected PosSale $sale,
        protected PosOrderRepository $orders,
        protected SalesDocumentRepository $salesDocuments,
        protected SalesDocumentService $documents,
        protected InvoiceSettlement $settlement,
        protected LoyaltySales $loyaltySales,
        protected RowLockRepository $rows,
    ) {}

    /** $order - locked, waiting for its payment - completed if it is paid now. Whether it was. */
    public function completeIfPaid(Workspace $workspace, User $user, PosOrder $order): bool
    {
        $this->orders->withPayments($order);

        if ($order->payments->contains(fn (PosOrderPayment $payment) => $payment->isPending()) || bccomp($order->toPay(), '0', 2) > 0) {
            return false;
        }

        $invoice = $this->rows->lock($order->invoice);
        $today   = $this->documents->today($workspace);

        $this->salesDocuments->update($invoice, [
            'status'        => SalesDocumentStatus::Issued,
            'document_date' => $today,
            'due_date'      => CarbonImmutable::parse($today)->addDays((int) $invoice->payment_terms)->toDateString(),
            'issued_at'     => now(),
            'updated_by'    => $user->id,
        ]);

        $balance = (string) $invoice->balance_due;

        foreach ($order->payments->where('status', PosOrderPayment::COMPLETED) as $payment) {
            $balance = bcsub($balance, (string) $payment->amount, 2);

            $this->record($workspace, $user, $order, $payment, $balance, $today);
        }

        $this->orders->update($order, ['status' => PosOrder::COMPLETED, 'completed_at' => now()]);
        $this->settlement->settle($invoice);
        // Doc 21 Phase F2c: its loyalty points, as a sale made at once gives them.
        $this->loyaltySales->issued($invoice);

        return true;
    }

    /** $payment of $order recorded: the customer payment it is, into its account, dated $today - the invoice owing $balance after it. */
    public function record(Workspace $workspace, User $user, PosOrder $order, PosOrderPayment $payment, string $balance, string $today): void
    {
        if ($payment->payment_account_id === null) {
            $this->refuse("The account this {$payment->method_name} payment was to go into is gone: ".($order->isWaiting()
                ? 'cancel the sale, and sell it again.'
                : 'decline it, and take the payment again from the invoice.'));
        }

        $received = $this->sale->receive($workspace, $user, $order->invoice, $order->location_id, $payment->payment_account_id, [
            'method' => $payment->method_type, 'reference' => $payment->reference, 'amount' => (string) $payment->amount,
        ], $balance, $order->currency, (string) $order->exchange_rate, $today, WorkspaceApps::for($workspace)->row('pos')?->app_id);

        $this->orders->updatePayment($payment, ['sales_payment_id' => $received->id]);
    }
}
