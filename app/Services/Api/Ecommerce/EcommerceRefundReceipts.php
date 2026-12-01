<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\Workspace;
use App\Repositories\User\EcommerceRefundRepository;
use App\Services\Documents\DocumentPdf;

/**
 * An online order's refund receipt (Doc 19 section 19.39 - Phase J2c): the
 * document of what went back to the customer - for a refund that paid
 * something back, numbered RF-00001. Seen by whoever may view the order
 * where its location may be used. A refund kept whole as credit has none.
 */
class EcommerceRefundReceipts
{
    public function __construct(
        protected EcommerceOrderService $orderService,
        protected EcommerceRefundRepository $refunds,
        protected DocumentPdf $documentPdf,
    ) {}

    /** @return array{0: string, 1: string} refund $refundId of order $id: its receipt's file name, and the PDF */
    public function pdf(Workspace $workspace, int $id, int $refundId): array
    {
        $order  = $this->orderService->find($workspace, $id);
        $refund = $this->refunds->receiptOf($order, $refundId) ?? abort(404, 'There is no such refund receipt.');

        return $this->documentPdf->refundReceipt($workspace, $refund);
    }
}
