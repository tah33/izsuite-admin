<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;
use App\Enums\ExpenseStatus;
use App\Enums\PurchaseStatus;
use App\Enums\SalesDocumentStatus;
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
use App\Repositories\User\SalesDocumentRepository;
use App\Repositories\User\WorkspaceFileRepository;
use App\Services\Api\Sales\SalesSnapshots;
use App\Services\Files\FileStorage;
use App\Services\Shared\BusinessCalendar;
use App\Support\Decimal;

/**
 * The shared document-rendering service (Doc 14 section 14.13): a sales
 * document, a payment receipt, a purchase's or an expense's record or a
 * supplier or expense payment voucher drawn up as HTML - for its PDF, its print and its
 * secure link alike - in its template's colour, font, layout and formats. And
 * a POS sale's receipt, for a receipt printer's roll (Doc 18 Phase C4), and an
 * online order's shipment's packing slip (Doc 19 Phase G2).
 *
 * A numbered document is drawn from what it kept: the business, the customer,
 * supplier or payee and the template as they were (Doc 06 section 15). A draft
 * shows them as they are now. The logo and a signature image travel inside the HTML. What
 * is only the business's own - internal notes, account balances - never
 * appears. "Powered by izSuite" always does (Billing Starter).
 */
class DocumentRenderer
{
    public function __construct(
        protected DocumentTemplates $documentTemplates,
        protected DocumentSheet $documentSheet,
        protected PurchaseSheet $purchaseSheet,
        protected ExpenseSheet $expenseSheet,
        protected PosReceiptSheet $posReceiptSheet,
        protected PosSessionReportSheet $posSessionReportSheet,
        protected PackingSlipSheet $packingSlipSheet,
        protected CustomerSubscriptionSheet $customerSubscriptionSheet,
        protected SalesSnapshots $salesSnapshots,
        protected SalesDocumentRepository $salesDocumentRepository,
        protected BusinessCalendar $calendar,
        protected WorkspaceFileRepository $workspaceFileRepository,
        protected FileStorage $fileStorage,
    ) {}

    /**
     * Which version a revised document is, and the day it became that one
     * (Doc 08 section 12) - null while it is the original.
     *
     * @return array{number: int, date: string}|null
     */
    private function revision(Workspace $workspace, SalesDocument $document, DocumentFormat $format): ?array
    {
        return $document->revision
            ? ['number' => $document->revision, 'date' => $format->date($this->salesDocumentRepository->revisedAt($document)?->copy()->setTimezone($this->calendar->timezone($workspace))->toDateString())]
            : null;
    }

    /**
     * $pdfUrl draws it for a screen, as its secure link shows it, with a link
     * to download its PDF - and $screen, the customer's answer and comment
     * forms under it (Doc 16 Phase G2, CustomerResponses::screen). A template
     * preview's sample carries the settings being tried as its snapshot.
     */
    public function sales(Workspace $workspace, SalesDocument $document, ?string $pdfUrl = null, ?array $screen = null, ?array $pay = null): RenderedDocument
    {
        $template = $this->documentTemplates->settingsFor($workspace, $document->type, $document->template_snapshot);
        $format   = DocumentFormat::of($template);
        $business = $document->business_snapshot ?? $this->salesSnapshots->business($workspace, $document->location, $document->type->isPaidFrom() ? $document->currency : null);
        $customer = $document->customer_snapshot ?? ($document->contact ? $this->salesSnapshots->customerOf($document) : null);
        // A sales order's deposit invoice says so (Doc 16 Phase D2).
        $label    = $document->is_deposit ? 'Deposit Invoice' : $document->type->label();
        // Where it goes, once the document says how or when (Doc 16 Phase A): its own address, else the customer's.
        $shipping = $document->shipping_address || $document->shipping_method || $document->shipping_terms || $document->expected_delivery_date;

        $data = [
            'title'     => $document->number ? "{$label} {$document->number}" : "Draft {$label}",
            'label'     => $label,
            'number'    => $document->number,
            'revision'  => $this->revision($workspace, $document, $format),
            'stamp'     => $this->stamp($document),
            'template'  => $template,
            'business'  => $business,
            'logo'      => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
            'signature' => $this->image($workspace, $template['signature_file_id'] ?? null),
            'customer'  => $customer,
            'shipTo'    => $shipping && $customer ? ($customer['shipping_address'] ?? $customer['billing_address'] ?? null) : null,
            'partyLabel' => match ($document->type) {
                DocumentType::Invoice, DocumentType::Proforma, DocumentType::SalesOrder => 'Bill To',
                DocumentType::CreditNote                       => 'Credit To',
                default                                        => 'Prepared For',
            },
            'facts'     => $this->documentSheet->facts($document, $format, $template, $workspace->base_currency),
            'columns'   => $this->documentSheet->columns($document, $template),
            'lines'     => $this->documentSheet->lines($document, $format, $template),
            'totals'    => $this->documentSheet->totals($document, $format, $workspace->base_currency),
            'texts'     => $this->documentSheet->texts($document, $template, $business['payment_accounts'] ?? []),
            'proforma'  => $document->type === DocumentType::Proforma,
            'lang'      => $template['language'],
            'pdfUrl'    => $pdfUrl,
            'screen'    => $pdfUrl ? $screen : null,
            // Doc 20 Phase G3a: a subscription's invoice's payment form, on screen.
            'pay'       => $pdfUrl ? $pay : null,
        ];

        return new RenderedDocument(
            view('documents.sales', $data)->render(),
            $this->footer($template, $business),
            $template['paper_size'],
            $this->filename($label, $document->number, $document->id),
        );
    }

    /**
     * A sales order's delivery note (Doc 16 Phase C), in the order's template,
     * with its business and customer as the order kept them. It goes to its
     * own address, else the order's shipping address, else the customer's.
     */
    public function delivery(Workspace $workspace, SalesDelivery $delivery): RenderedDocument
    {
        $order    = $delivery->order;
        $template = $this->documentTemplates->settingsFor($workspace, DocumentType::SalesOrder, $order->template_snapshot);
        $format   = DocumentFormat::of($template);
        $business = $order->business_snapshot ?? $this->salesSnapshots->business($workspace, $order->location);
        $customer = $order->customer_snapshot ?? ($order->contact ? $this->salesSnapshots->customerOf($order) : null);
        $label    = DocumentType::Delivery->label();

        $data = [
            'title'      => $delivery->number ? "{$label} {$delivery->number}" : "Draft {$label}",
            'number'     => $delivery->number,
            'stamp'      => match ($delivery->status) {
                SalesDelivery::DRAFT     => 'Draft',
                SalesDelivery::CANCELLED => 'Cancelled',
                default                  => null,
            },
            'label'      => $label,
            'template'   => $template,
            'business'   => $business,
            'logo'       => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
            'customer'   => $customer,
            'partyLabel' => 'Customer',
            'shipTo'     => $delivery->shipping_address
                ? $this->salesSnapshots->addressLines($delivery->shipping_address)
                : ($customer['shipping_address'] ?? $customer['billing_address'] ?? null),
            'facts'      => array_values(array_filter([
                ['Date', $format->date($delivery->delivery_date)],
                ['Order', (string) $order->number],
                $delivery->carrier ? ['Carrier', $delivery->carrier] : null,
                $delivery->tracking_number ? ['Tracking No.', $delivery->tracking_number] : null,
                $delivery->vehicle ? ['Vehicle or Driver', $delivery->vehicle] : null,
                $delivery->delivered_on ? ['Delivered On', $format->date($delivery->delivered_on)] : null,
            ])),
            'rows'       => $delivery->lines->map(fn ($line) => [
                'name'     => $line->orderLine?->name,
                'quantity' => $format->quantity((string) $line->quantity),
                'unit'     => $line->orderLine?->unit,
            ])->all(),
            'notes'      => $delivery->notes,
            'recipient'  => $delivery->recipient_name,
            'lang'       => $template['language'],
        ];

        return new RenderedDocument(
            view('documents.delivery', $data)->render(),
            $this->footer($template, $business),
            $template['paper_size'],
            $this->filename('Delivery-Note', $delivery->number, $delivery->id),
        );
    }

    /**
     * An online order's shipment's packing slip (Doc 19 Phase G2), in the
     * template of the invoice its confirmation issued, with the business as
     * that invoice kept it - or as it is now, without one. It goes in the
     * parcel: no prices, and never the business's own notes. A cancelled
     * shipment's says so across it. Expects the order with its lines,
     * location and invoice whole, and the shipment with its lines.
     */
    public function packingSlip(Workspace $workspace, EcommerceOrder $order, EcommerceFulfilment $shipment): RenderedDocument
    {
        $invoice  = $order->invoice;
        $template = $this->documentTemplates->settingsFor($workspace, DocumentType::Invoice, $invoice?->template_snapshot);
        $format   = DocumentFormat::of($template);
        $business = $invoice?->business_snapshot ?? $this->salesSnapshots->business($workspace, $order->location);
        $name     = "{$order->number} Shipment {$shipment->sequence}";

        $data = [
            'title'      => "Packing Slip {$name}",
            'number'     => $order->number,
            'stamp'      => $shipment->status === EcommerceFulfilment::CANCELLED ? 'Cancelled' : null,
            'label'      => 'Packing Slip',
            'template'   => $template,
            'business'   => $business,
            'logo'       => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
            'customer'   => $this->packingSlipSheet->customer($order),
            'partyLabel' => 'Customer',
            'shipTo'     => $this->packingSlipSheet->shipTo($order),
            'facts'      => $this->packingSlipSheet->facts($workspace, $order, $shipment, $format),
            ...$this->packingSlipSheet->lines($order, $shipment, $format),
            'part'       => $this->packingSlipSheet->part($order, $shipment),
            'lang'       => $template['language'],
        ];

        return new RenderedDocument(
            view('documents.packing-slip', $data)->render(),
            $this->footer($template, $business),
            $template['paper_size'],
            $this->filename('Packing-Slip', $name, $shipment->id),
        );
    }

    /**
     * A subscription's confirmation (Doc 20 section 20.29 - Phase H3), in the
     * invoice's template, with the business as it is now at its location:
     * what it bills and when. One that has ended says so across it. Expects
     * it as CustomerSubscriptionRepository::loadForDocument() loads it.
     */
    public function subscription(Workspace $workspace, CustomerSubscription $subscription): RenderedDocument
    {
        $template = $this->documentTemplates->settingsFor($workspace, DocumentType::Invoice, null);
        $format   = DocumentFormat::of($template);
        $business = $this->salesSnapshots->business($workspace, $subscription->location, $subscription->currency);
        $sheet    = $this->customerSubscriptionSheet;

        $data = [
            'title'      => "Subscription {$subscription->number}",
            'number'     => $subscription->number,
            'stamp'      => $sheet->stamp($subscription),
            'label'      => 'Subscription Confirmation',
            'template'   => $template,
            'business'   => $business,
            'logo'       => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
            'customer'   => $sheet->customer($subscription),
            'partyLabel' => 'Customer',
            'shipTo'     => null,
            'facts'      => $sheet->facts($workspace, $subscription, $format),
            'groups'     => $sheet->groups($subscription, $format),
            'totals'     => $sheet->totals($subscription, $format),
            'texts'      => $sheet->texts($subscription),
            'signature'  => $this->image($workspace, $template['signature_file_id'] ?? null),
            'lang'       => $template['language'],
        ];

        return new RenderedDocument(
            view('documents.subscription', $data)->render(),
            $this->footer($template, $business),
            $template['paper_size'],
            $this->filename('Subscription', $subscription->number, $subscription->id),
        );
    }

    /**
     * An online order's refund receipt (Doc 19 Phase J2c), on the payment
     * receipt's sheet in its invoice's template, the business as that invoice
     * kept it: what went back to the customer, by which method and out of
     * which account, the order, its return and credit note, what was credited
     * and kept as credit, and why. A reversed refund payment says so across it.
     */
    public function refundReceipt(Workspace $workspace, EcommerceRefund $refund): RenderedDocument
    {
        $order    = $refund->order;
        $invoice  = $order->invoice;
        $payment  = $refund->payment;
        $template = $this->documentTemplates->settingsFor($workspace, DocumentType::Invoice, $invoice?->template_snapshot);
        $format   = DocumentFormat::of($template);
        $business = $invoice?->business_snapshot ?? $this->salesSnapshots->business($workspace, $order->location);
        $money    = fn ($amount) => $format->money((string) $amount, $refund->currency);

        $data = [
            'title'     => "Refund Receipt {$refund->number}",
            'number'    => $refund->number,
            'stamp'     => $payment && ! $payment->isCompleted() ? 'Reversed' : null,
            'template'  => $template,
            'business'  => $business,
            'logo'      => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
            'signature' => $this->image($workspace, $template['signature_file_id'] ?? null),
            'customer'  => $invoice?->customer_snapshot ?? ['name' => $order->customer['name'] ?? $order->contact?->name],
            'rows'      => array_values(array_filter([
                ['Refund Number', (string) $refund->number],
                ['Refund Date', $format->date($payment->payment_date ?? $refund->created_at->toDateString())],
                ['Order', $order->number],
                $refund->return ? ['Return', $refund->return->number] : null,
                $refund->creditNote ? ['Credit Note', $refund->creditNote->number] : null,
                $refund->method_name ? ['Paid Back By', $refund->method_name] : null,
                $payment?->account ? ['Paid From', $payment->account->name] : null,
                // Doc 21 Phase H2e: what went back to the gift cards that paid the order, each by its last four.
                Decimal::isZero((string) $refund->gift_card_refunded) ? null : ['Back to Gift Cards', $money($refund->gift_card_refunded).' ('.implode(', ', array_map(fn (array $card) => '••••'.$card['last4'], $refund->gift_cards ?? [])).')'],
                ['Credited', $money($refund->total)],
                Decimal::isZero((string) $refund->kept) ? null : ['Kept as Credit', $money($refund->kept)],
                ['Reason', $refund->reason],
            ])),
            'amount'         => $money($refund->refunded),
            'heading'        => 'Refund Receipt',
            'partyLabel'     => 'Refunded To',
            'amountLabel'    => 'Amount Refunded',
            'signatureLabel' => 'Refunded By',
            'lang'      => $template['language'],
            'pdfUrl'    => null,
        ];

        return new RenderedDocument(
            view('documents.receipt', $data)->render(),
            $this->footer($template, $business),
            $template['paper_size'],
            $this->filename('Refund-Receipt', $refund->number, $refund->id),
        );
    }

    public function receipt(Workspace $workspace, SalesPayment $payment): RenderedDocument
    {
        $template = $this->documentTemplates->settingsFor($workspace, DocumentType::CustomerReceipt, $payment->template_snapshot);
        $format   = DocumentFormat::of($template);
        $document = $payment->document;
        $business = $document->business_snapshot ?? $this->salesSnapshots->business($workspace, $document->location);

        $data = [
            'title'     => "Payment Receipt {$payment->number}",
            'number'    => $payment->number,
            'stamp'     => $payment->isCompleted() ? null : 'Reversed',
            'template'  => $template,
            'business'  => $business,
            'logo'      => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
            'signature' => $this->image($workspace, $template['signature_file_id'] ?? null),
            'customer'  => $document->customer_snapshot ?? ($payment->contact ? $this->salesSnapshots->customer($payment->contact) : null),
            'rows'      => $this->documentSheet->receiptRows($payment, $format),
            'amount'    => $format->money((string) $payment->amount, $payment->account->currency),
            'heading'        => 'Payment Receipt',
            'partyLabel'     => 'Received From',
            'amountLabel'    => 'Amount Received',
            'signatureLabel' => 'Received By',
            'lang'      => $template['language'],
            'pdfUrl'    => null,
        ];

        return new RenderedDocument(
            view('documents.receipt', $data)->render(),
            $this->footer($template, $business),
            $template['paper_size'],
            $this->filename('Receipt', $payment->number, $payment->id),
        );
    }

    /** A purchase's record (Doc 09 section 10): its supplier, their invoice, its lines and what it still owes. */
    public function purchase(Workspace $workspace, Purchase $purchase): RenderedDocument
    {
        $template = $this->documentTemplates->settingsFor($workspace, DocumentType::Purchase, $purchase->template_snapshot);
        $format   = DocumentFormat::of($template);
        $business = $purchase->business_snapshot ?? $this->salesSnapshots->business($workspace, $purchase->location);

        $data = [
            'title'      => $purchase->number ? "Purchase {$purchase->number}" : 'Draft Purchase',
            'label'      => 'Purchase',
            'number'     => $purchase->number,
            'stamp'      => match (true) {
                $purchase->status === PurchaseStatus::Draft                                         => 'Draft',
                $purchase->status === PurchaseStatus::Void                                          => 'Void',
                $purchase->payment_status === Purchase::PAYMENT_PAID && Decimal::isZero((string) $purchase->balance_due) => 'Paid',
                default                                                                             => null,
            },
            'template'   => $template,
            'business'   => $business,
            'logo'       => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
            'signature'  => $this->image($workspace, $template['signature_file_id'] ?? null),
            'customer'   => $purchase->supplier_snapshot ?? ($purchase->contact ? $this->salesSnapshots->customer($purchase->contact) : null),
            'partyLabel' => 'Supplier',
            'facts'      => $this->purchaseSheet->facts($purchase, $format, $template, $workspace->base_currency),
            'columns'    => $this->documentSheet->columns($purchase, $template),
            'lines'      => $this->documentSheet->lines($purchase, $format, $template),
            'totals'     => $this->purchaseSheet->totals($purchase, $format, $workspace->base_currency),
            'texts'      => $this->purchaseSheet->texts($purchase, $template),
            'lang'       => $template['language'],
        ];

        return new RenderedDocument(
            view('documents.record', $data)->render(),
            $this->footer($template, $business),
            $template['paper_size'],
            $this->filename('Purchase', $purchase->number, $purchase->id),
        );
    }

    /** An expense's record (Doc 10 section 10): its payee, the receipt, its lines and what it still owes. */
    public function expense(Workspace $workspace, Expense $expense): RenderedDocument
    {
        $template = $this->documentTemplates->settingsFor($workspace, DocumentType::Expense, $expense->template_snapshot);
        $format   = DocumentFormat::of($template);
        $business = $expense->business_snapshot ?? $this->salesSnapshots->business($workspace, $expense->location);

        $data = [
            'title'        => $expense->number ? "Expense {$expense->number}" : 'Draft Expense',
            'label'        => 'Expense',
            'number'       => $expense->number,
            'stamp'        => match (true) {
                $expense->status === ExpenseStatus::Draft                                         => 'Draft',
                $expense->status === ExpenseStatus::Void                                          => 'Void',
                $expense->payment_status === Expense::PAYMENT_PAID && Decimal::isZero((string) $expense->balance_due) => 'Paid',
                default                                                                           => null,
            },
            'template'     => $template,
            'business'     => $business,
            'logo'         => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
            'signature'    => $this->image($workspace, $template['signature_file_id'] ?? null),
            'customer'     => $expense->payee_snapshot
                ?? ($expense->contact ? $this->salesSnapshots->customer($expense->contact) : ($expense->payee_name ? ['name' => $expense->payee_name] : null)),
            'partyLabel'   => 'Payee',
            'itemHeading'  => 'Category',
            'priceHeading' => 'Unit Amount',
            'facts'        => $this->expenseSheet->facts($expense, $format, $template, $workspace->base_currency),
            'columns'      => $this->expenseSheet->columns($expense, $template),
            'lines'        => $this->expenseSheet->lines($expense, $format, $template),
            'totals'       => $this->expenseSheet->totals($expense, $format, $workspace->base_currency),
            'texts'        => $this->expenseSheet->texts($expense, $template),
            'lang'         => $template['language'],
        ];

        return new RenderedDocument(
            view('documents.record', $data)->render(),
            $this->footer($template, $business),
            $template['paper_size'],
            $this->filename('Expense', $expense->number, $expense->id),
        );
    }

    /** A supplier payment's voucher (Doc 06 section 13): who was paid, how much, for which purchase. */
    public function supplierVoucher(Workspace $workspace, SupplierPayment $payment): RenderedDocument
    {
        $template = $this->documentTemplates->settingsFor($workspace, DocumentType::SupplierVoucher, $payment->template_snapshot);
        $format   = DocumentFormat::of($template);
        $purchase = $payment->purchase;
        $business = $purchase->business_snapshot ?? $this->salesSnapshots->business($workspace, $purchase->location);

        $data = [
            'title'          => "Supplier Payment Voucher {$payment->number}",
            'number'         => $payment->number,
            'stamp'          => $payment->isCompleted() ? null : 'Reversed',
            'template'       => $template,
            'business'       => $business,
            'logo'           => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
            'signature'      => $this->image($workspace, $template['signature_file_id'] ?? null),
            'customer'       => $purchase->supplier_snapshot ?? ($payment->contact ? $this->salesSnapshots->customer($payment->contact) : null),
            'rows'           => $this->purchaseSheet->voucherRows($payment, $format),
            'amount'         => $format->money((string) $payment->amount, $payment->account->currency),
            'heading'        => 'Payment Voucher',
            'partyLabel'     => 'Paid To',
            'amountLabel'    => 'Amount Paid',
            'signatureLabel' => 'Authorised By',
            'lang'           => $template['language'],
        ];

        return new RenderedDocument(
            view('documents.receipt', $data)->render(),
            $this->footer($template, $business),
            $template['paper_size'],
            $this->filename('Voucher', $payment->number, $payment->id),
        );
    }

    /** An expense payment's voucher (Doc 06 section 13): who was paid, how much, for which expense. */
    public function expenseVoucher(Workspace $workspace, ExpensePayment $payment): RenderedDocument
    {
        $template = $this->documentTemplates->settingsFor($workspace, DocumentType::ExpenseVoucher, $payment->template_snapshot);
        $format   = DocumentFormat::of($template);
        $expense  = $payment->expense;
        $business = $expense->business_snapshot ?? $this->salesSnapshots->business($workspace, $expense->location);

        $data = [
            'title'          => "Expense Payment Voucher {$payment->number}",
            'number'         => $payment->number,
            'stamp'          => $payment->isCompleted() ? null : 'Reversed',
            'template'       => $template,
            'business'       => $business,
            'logo'           => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
            'signature'      => $this->image($workspace, $template['signature_file_id'] ?? null),
            'customer'       => $expense->payee_snapshot
                ?? ($payment->contact ? $this->salesSnapshots->customer($payment->contact) : ($expense->payee_name ? ['name' => $expense->payee_name] : null)),
            'rows'           => $this->expenseSheet->voucherRows($payment, $format),
            'amount'         => $format->money((string) $payment->amount, $payment->account->currency),
            'heading'        => 'Payment Voucher',
            'partyLabel'     => 'Paid To',
            'amountLabel'    => 'Amount Paid',
            'signatureLabel' => 'Authorised By',
            'lang'           => $template['language'],
        ];

        return new RenderedDocument(
            view('documents.receipt', $data)->render(),
            $this->footer($template, $business),
            $template['paper_size'],
            $this->filename('Voucher', $payment->number, $payment->id),
        );
    }

    /**
     * A POS sale's receipt (Doc 18 section 18.19 - Phase C4), on an 80 mm
     * roll, drawn from what its invoice kept - the business as it was, its
     * template's language and formats - and the return policy and footer the
     * order kept. A copy after the first says Reprint ($reprint). Each gift
     * card it sold shows its whole code on the first copy alone ($codes, Doc 21
     * Phase H2i) - a reprint, and the receipt e-mailed, its last four. Its foot is
     * empty: a receipt has no pages to count, and says "Powered by izSuite"
     * itself, as its invoice was issued with it.
     */
    public function posReceipt(Workspace $workspace, PosOrder $order, bool $reprint, bool $codes = false): RenderedDocument
    {
        $invoice  = $order->invoice;
        $template = $this->documentTemplates->settingsFor($workspace, DocumentType::Invoice, $invoice->template_snapshot);
        $format   = DocumentFormat::of($template);
        $business = $invoice->business_snapshot ?? $this->salesSnapshots->business($workspace, $invoice->location);
        $texts    = $order->receipt_texts ?? [];

        $data = [
            'title'        => "Receipt {$order->number}",
            'number'       => $order->number,
            'reprint'      => $reprint,
            'business'     => $business,
            'logo'         => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
            ...$this->posReceiptSheet->facts($workspace, $order, $format),
            'lines'        => $this->posReceiptSheet->lines($order, $format),
            ...$this->posReceiptSheet->totals($order, $format),
            'payments'     => $this->posReceiptSheet->payments($order, $format),
            // Doc 21 Phase H2i: each gift card it sold - its whole code on the first copy alone.
            'cardsSold'    => $this->posReceiptSheet->giftCardsSold($order, $format, $codes),
            'cardCodes'    => $codes,
            'returnPolicy' => $texts['return_policy'] ?? null,
            'footer'       => $texts['footer'] ?? null,
            'poweredBy'    => $business['powered_by'] ?? true,
            'lang'         => $template['language'],
        ];

        return new RenderedDocument(
            view('documents.pos-receipt', $data)->render(),
            '<!DOCTYPE html><html><body></body></html>',
            'receipt',
            $this->filename('Receipt', $order->number, $order->id),
        );
    }

    /**
     * A POS return's refund receipt (Doc 18 section 18.24 - Phase E2), on the
     * receipt's roll: drawn from what its credit note kept - the business as
     * it was, its template's language and formats - naming its sale.
     */
    public function posRefundReceipt(Workspace $workspace, PosReturn $return): RenderedDocument
    {
        $note     = $return->creditNote;
        $template = $this->documentTemplates->settingsFor($workspace, DocumentType::CreditNote, $note->template_snapshot);
        $format   = DocumentFormat::of($template);
        $business = $note->business_snapshot ?? $this->salesSnapshots->business($workspace, $note->location);

        $data = [
            'title'        => "Refund Receipt {$return->number}",
            'heading'      => 'Refund Receipt',
            'numberLabel'  => 'Return',
            'number'       => $return->number,
            'sale'         => $return->order?->number,
            'reprint'      => false,
            'business'     => $business,
            'logo'         => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
            ...$this->posReceiptSheet->refund($workspace, $return, $format),
            'returnPolicy' => null,
            'footer'       => null,
            'poweredBy'    => $business['powered_by'] ?? true,
            'lang'         => $template['language'],
        ];

        return new RenderedDocument(
            view('documents.pos-receipt', $data)->render(),
            '<!DOCTYPE html><html><body></body></html>',
            'receipt',
            $this->filename('Refund-Receipt', $return->number, $return->id),
        );
    }

    /** DRAFT, VOID, CANCELLED - or PAID for an invoice settled in full. */
    private function stamp(SalesDocument $document): ?string
    {
        return match (true) {
            $document->status === SalesDocumentStatus::Draft     => 'Draft',
            // A Point of Sale invoice waiting for its payment (Doc 18 section 18.10): no sale yet.
            $document->status === SalesDocumentStatus::PaymentPending => 'Payment Pending',
            $document->status === SalesDocumentStatus::Void      => 'Void',
            $document->status === SalesDocumentStatus::Cancelled => 'Cancelled',
            $document->type === DocumentType::Invoice && in_array($document->payment_status, ['paid', 'refunded'], true)
                && Decimal::isZero((string) $document->balance_due) => 'Paid',
            default                                               => null,
        };
    }

    /**
     * The foot of each page, "Powered by izSuite" included as the document
     * was issued with it (Doc 13 section 18): its business snapshot says so.
     * One issued before plans could take it off has no word, so it keeps it;
     * a draft follows the plan the business is on now.
     */
    private function footer(array $template, array $business): string
    {
        return view('documents.footer', ['template' => $template, 'poweredBy' => $business['powered_by'] ?? true])->render();
    }

    /** A business file - the logo, a signature - as a data: address, or null when it is not there. */
    private function image(Workspace $workspace, ?int $fileId): ?string
    {
        $file = $fileId ? $this->workspaceFileRepository->findFor($workspace, $fileId) : null;

        return $file ? $this->fileStorage->dataUri($file) : null;
    }

    /**
     * "Invoice-INV-00001.pdf", or "Invoice-draft-12.pdf" before it is
     * numbered. A number's slashes - INV/2026/1 - become dashes in a file name.
     */
    /**
     * A POS session's X report - its totals as they stand, $closing null -
     * or its Z report, from $closing (Doc 18 sections 18.27 and 18.28 -
     * Phase F3), on the receipt's roll: the business as it is now, with the
     * register's location, in the invoice template's language and formats.
     */
    public function posSessionReport(Workspace $workspace, PosSession $session, array $totals, ?PosSessionClosing $closing): RenderedDocument
    {
        $template = $this->documentTemplates->settingsFor($workspace, DocumentType::Invoice, null);
        $format   = DocumentFormat::of($template);
        $business = $this->salesSnapshots->business($workspace, $session->register->location, $session->currency);
        $label    = $closing ? 'Z Report' : 'X Report';

        $data = [
            'title'     => "{$label} {$session->number}",
            'business'  => $business,
            'logo'      => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
            ...$this->posSessionReportSheet->of($workspace, $session, $totals, $closing, $format),
            'poweredBy' => $business['powered_by'] ?? true,
            'lang'      => $template['language'],
        ];

        return new RenderedDocument(
            view('documents.pos-session-report', $data)->render(),
            '<!DOCTYPE html><html><body></body></html>',
            'receipt',
            $this->filename($label, $session->number, $session->id),
        );
    }

    /** A receipt printer's test page (Doc 18 Phase I3), on the receipt roll: the business, the register, the printer, and when. */
    public function posDeviceTest(Workspace $workspace, PosRegister $register, PosDevice $device, string $printed): RenderedDocument
    {
        $template = $this->documentTemplates->settingsFor($workspace, DocumentType::Invoice, null);
        $business = $this->salesSnapshots->business($workspace, $register->location, $register->currency);

        return new RenderedDocument(
            view('documents.pos-device-test', [
                'title'     => "Test Page {$device->name}",
                'business'  => $business,
                'logo'      => $this->image($workspace, $template['show_logo'] ? ($business['logo_file_id'] ?? null) : null),
                'register'  => "{$register->name} ({$register->code})",
                'printer'   => $device->name,
                'printed'   => $printed,
                'poweredBy' => $business['powered_by'] ?? true,
                'lang'      => $template['language'],
            ])->render(),
            '<!DOCTYPE html><html><body></body></html>',
            'receipt',
            $this->filename('Test Page', $device->name, $device->id),
        );
    }

    private function filename(string $label, ?string $number, int $id): string
    {
        return str_replace([' ', '/', '\\'], '-', $label.'-'.($number ?? "draft-{$id}")).'.pdf';
    }
}
