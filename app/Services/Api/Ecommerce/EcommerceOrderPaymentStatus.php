<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceOrder;
use App\Models\User\SalesDocument;
use App\Repositories\User\EcommerceOrderRepository;
use App\Repositories\User\EcommercePaymentLinkRepository;

/**
 * An online order's payment status following its invoice (Doc 19 section
 * 19.22 - Phase F3), each time the invoice is settled again
 * (InvoiceSettlement) - whether its payment was recorded on the order's page
 * or in Sales, or reversed in Sales: Partially Paid, Paid or Refunded as the
 * invoice is - and (Phase I2a) Partially Refunded while some of what it was
 * paid went back through a credit note's refund, but not all. It follows the
 * money: an invoice settled by credit notes alone, with no payment in it,
 * leaves its order as unpaid as it was. Owing all of it again - its payments reversed - it is Unpaid;
 * while nothing was paid, a payment waiting to be confirmed (Pending) or
 * marked failed stays so. Paid in full, its payment links still active are
 * Paid too (Phase F6a): they have nothing left to ask - and (Phase G3a) its
 * digital products are delivered (EcommerceOrderDeliveries::release). Its
 * status follows as well (Phase G1, EcommerceOrderProgress): delivered and
 * now paid, it is Completed; completed and owing again, Processing.
 */
class EcommerceOrderPaymentStatus
{
    private const SETTLED = [EcommerceOrder::PARTIALLY_PAID, EcommerceOrder::PAID, 'partially_refunded', 'refunded'];

    public function __construct(
        protected EcommerceOrderRepository $orders,
        protected EcommercePaymentLinkRepository $links,
        protected EcommerceOrderProgress $progress,
        protected EcommerceOrderDeliveries $deliveries,
    ) {}

    public function follow(SalesDocument $invoice): void
    {
        $order = $this->orders->ofInvoice($invoice);

        if (! $order) {
            return;
        }

        // Phase I2a: it follows the money - an invoice settled by credit alone, no payment in it, paid nothing.
        // Doc 21 Phase H2e: what gift cards paid of it too - a payment taken before, as money is.
        $paid   = bccomp((string) $invoice->amount_paid, '0', 2) > 0 || bccomp((string) $invoice->gift_card_amount, '0', 2) > 0;
        $status = match (true) {
            $paid && $invoice->payment_status === EcommerceOrder::REFUNDED => EcommerceOrder::REFUNDED,
            // Phase I2a: some of what it was paid went back, the rest kept.
            $paid && in_array($invoice->payment_status, [EcommerceOrder::PARTIALLY_PAID, EcommerceOrder::PAID], true) && bccomp((string) $invoice->refunded_amount, '0', 2) > 0 => EcommerceOrder::PARTIALLY_REFUNDED,
            $paid && in_array($invoice->payment_status, [EcommerceOrder::PARTIALLY_PAID, EcommerceOrder::PAID], true) => $invoice->payment_status,
            ! $paid || $invoice->payment_status === SalesDocument::PAYMENT_UNPAID => in_array($order->payment_status, self::SETTLED, true) ? EcommerceOrder::UNPAID : $order->payment_status,
            default => $order->payment_status,
        };

        if ($status !== $order->payment_status) {
            $this->orders->update($order, ['payment_status' => $status]);
        }

        // Phase F6a: paid in full, however it came in, its links still active have nothing left to ask - and (Phase G3a) its
        // digital products are delivered as their items say.
        if ($status === EcommerceOrder::PAID) {
            $this->links->markActivePaid($order);
            $this->deliveries->release($order);
        }

        // Phase G1: delivered and paid, it is completed - or no longer, owing again.
        $this->progress->follow($order);
    }
}
