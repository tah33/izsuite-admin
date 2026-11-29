<?php

namespace App\Repositories\User;

use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceRefund;
use App\Models\User\SalesDocument;
use App\Models\User\SalesPayment;

/**
 * An online order's refunds (Doc 19 Phase I2a): one made for an order, and
 * the first payment of its invoice - the method and account a refund goes
 * back by.
 */
class EcommerceRefundRepository
{
    /** Made for $order, so its business, order and currency are never read from $data. */
    public function create(EcommerceOrder $order, array $data): EcommerceRefund
    {
        $refund = new EcommerceRefund([...$data, 'ecommerce_order_id' => $order->id, 'currency' => $order->currency]);
        $refund->workspace_id = $order->workspace_id;
        $refund->save();

        return $refund;
    }

    /** The refund $id with what its e-mail shows - its order and store, its return and its credit note's lines - or none. */
    public function findForEmail(int $id): ?EcommerceRefund
    {
        return EcommerceRefund::query()->with(['order.storefront', 'order.workspace', 'return:id,number', 'creditNote.lines'])->find($id);
    }

    /** $invoice's first completed customer payment into an account, with it - or none. */
    public function firstPaymentOf(SalesDocument $invoice): ?SalesPayment
    {
        return SalesPayment::query()
            ->where('sales_document_id', $invoice->id)
            ->where('kind', SalesPayment::PAYMENT)
            ->where('status', SalesPayment::COMPLETED)
            ->whereNotNull('payment_account_id')
            ->with('account')
            ->orderBy('payment_date')
            ->orderBy('id')
            ->first();
    }
}
