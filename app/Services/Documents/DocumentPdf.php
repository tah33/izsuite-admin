<?php

namespace App\Services\Documents;

use App\Models\User\CustomerSubscription;
use App\Models\User\EcommerceFulfilment;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceRefund;
use App\Models\User\Expense;
use App\Models\User\ExpensePayment;
use App\Models\User\PosDevice;
use App\Models\User\PosOrder;
use App\Models\User\PosRegister;
use App\Models\User\PosReturn;
use App\Models\User\PosSession;
use App\Models\User\PosSessionClosing;
use App\Models\User\Purchase;
use App\Models\User\SalesDelivery;
use App\Models\User\SalesDocument;
use App\Models\User\SalesPayment;
use App\Models\User\SupplierPayment;
use App\Models\User\Workspace;

/**
 * A document's PDF (Doc 06 section 15): drawn up by DocumentRenderer, made by
 * Gotenberg - A4 or Letter, every page with its number and "Powered by
 * izSuite". Made when asked for, from what the document kept, so the same
 * document always comes out the same.
 */
class DocumentPdf
{
    public function __construct(
        protected DocumentRenderer $documentRenderer,
        protected GotenbergClient $gotenbergClient,
    ) {}

    /** @return array{0: string, 1: string} its file name and its bytes */
    public function sales(Workspace $workspace, SalesDocument $document): array
    {
        return $this->made($this->documentRenderer->sales($workspace, $document));
    }

    /** @return array{0: string, 1: string} a sales order's delivery note (Doc 16 Phase C) */
    public function delivery(Workspace $workspace, SalesDelivery $delivery): array
    {
        return $this->made($this->documentRenderer->delivery($workspace, $delivery));
    }

    /** @return array{0: string, 1: string} an online order's shipment's packing slip (Doc 19 Phase G2) */
    public function packingSlip(Workspace $workspace, EcommerceOrder $order, EcommerceFulfilment $shipment): array
    {
        return $this->made($this->documentRenderer->packingSlip($workspace, $order, $shipment));
    }

    /** @return array{0: string, 1: string} a subscription's confirmation (Doc 20 Phase H3) */
    public function subscription(Workspace $workspace, CustomerSubscription $subscription): array
    {
        return $this->made($this->documentRenderer->subscription($workspace, $subscription));
    }

    /** @return array{0: string, 1: string} an online order's refund receipt (Doc 19 Phase J2c) */
    public function refundReceipt(Workspace $workspace, EcommerceRefund $refund): array
    {
        return $this->made($this->documentRenderer->refundReceipt($workspace, $refund));
    }

    /** @return array{0: string, 1: string} */
    public function receipt(Workspace $workspace, SalesPayment $payment): array
    {
        return $this->made($this->documentRenderer->receipt($workspace, $payment));
    }

    /** @return array{0: string, 1: string} */
    public function purchase(Workspace $workspace, Purchase $purchase): array
    {
        return $this->made($this->documentRenderer->purchase($workspace, $purchase));
    }

    /** @return array{0: string, 1: string} */
    public function expense(Workspace $workspace, Expense $expense): array
    {
        return $this->made($this->documentRenderer->expense($workspace, $expense));
    }

    /** @return array{0: string, 1: string} */
    public function expenseVoucher(Workspace $workspace, ExpensePayment $payment): array
    {
        return $this->made($this->documentRenderer->expenseVoucher($workspace, $payment));
    }

    /** @return array{0: string, 1: string} */
    public function supplierVoucher(Workspace $workspace, SupplierPayment $payment): array
    {
        return $this->made($this->documentRenderer->supplierVoucher($workspace, $payment));
    }

    /** @return array{0: string, 1: string} a POS sale's receipt, for a receipt printer's roll (Doc 18 Phase C4) - a copy after the first marked Reprint, the gift cards it sold with their codes on the first copy alone ($codes, Doc 21 Phase H2i) */
    public function posReceipt(Workspace $workspace, PosOrder $order, bool $reprint, bool $codes = false): array
    {
        return $this->made($this->documentRenderer->posReceipt($workspace, $order, $reprint, $codes));
    }

    /** @return array{0: string, 1: string} a POS return's refund receipt, on the receipt's roll (Doc 18 Phase E2) */
    public function posRefundReceipt(Workspace $workspace, PosReturn $return): array
    {
        return $this->made($this->documentRenderer->posRefundReceipt($workspace, $return));
    }

    /** @return array{0: string, 1: string} a POS session's X report - or, from $closing, its Z report - on the receipt's roll (Doc 18 Phase F3) */
    public function posSessionReport(Workspace $workspace, PosSession $session, array $totals, ?PosSessionClosing $closing): array
    {
        return $this->made($this->documentRenderer->posSessionReport($workspace, $session, $totals, $closing));
    }

    /** A receipt printer's test page (Doc 18 Phase I3). */
    public function posDeviceTest(Workspace $workspace, PosRegister $register, PosDevice $device, string $printed): array
    {
        return $this->made($this->documentRenderer->posDeviceTest($workspace, $register, $device, $printed));
    }

    private function made(RenderedDocument $rendered): array
    {
        return [$rendered->filename, $this->gotenbergClient->pdf($rendered->html, $rendered->paper, $rendered->footer)];
    }
}
