<?php

namespace App\Services\Api\Ecommerce;

use App\Enums\DocumentType;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceOrderLine;
use App\Models\User\EcommerceRefund;
use App\Models\User\EcommerceReturn;
use App\Models\User\EcommerceReturnLine;
use App\Models\User\SalesDocument;
use App\Models\User\SalesPayment;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\EcommerceOrderRepository;
use App\Repositories\User\EcommerceRefundRepository;
use App\Repositories\User\EcommerceReturnRepository;
use App\Repositories\User\SalesDocumentRepository;
use App\Services\Api\Sales\CreditNoteLines;
use App\Services\Api\Sales\CreditNoteRefunds;
use App\Services\Api\Sales\CreditNoteService;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Sales\SalesDocumentRules;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\User\Workspaces\WorkspaceSequence;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Refunding an online order (Doc 19 section 19.33 - Phase I2a), under Process
 * Refunds, from the order's page or from one of its received returns:
 *
 * - each of the order's invoice lines - its products, digital ones and
 *   services too, and its delivery - by how many and at what price each, as
 *   the Sales app's credit note takes them (CreditNoteLines): never more than
 *   is left to credit, never above the invoice's price; a return fills in its
 *   products that came back, as its order line stands on the invoice (the
 *   invoice's lines are the order's, in their order);
 * - a credit note of the invoice, issued at once and dated today, as POS's
 *   returns are (CreditNoteService), so it counts once;
 * - paid back - by choice - out of the account the order's first payment went
 *   into, by its method, or (Phase I2b) by another of the business's
 *   methods, with why (EcommerceRefundPayback), as Sales' customer refund
 *   (CreditNoteRefunds): never more than the order was paid and has not had
 *   back. The rest stays on the credit note as the customer's credit, or
 *   takes off what the order still owes (InvoiceSettlement), its payment
 *   status following;
 * - (Phase I2b) a digital product refunded in full - its whole invoice line
 *   credited - loses its access (EcommerceOrderDeliveries::revokeRefunded);
 * - kept as an EcommerceRefund, a return refunded Completed, its customer
 *   e-mailed and the order's log told. Never deleted: Sales reverses a
 *   refund made by mistake.
 */
class EcommerceOrderRefunds
{
    use RefusesConflicts;

    /** Paid back by the order's own method, or (Phase I2b) by another of the business's - or kept as the customer's credit. */
    public const METHOD = 'method';

    public const OTHER = 'other';

    public const CREDIT = 'credit';

    public function __construct(
        protected EcommerceOrderService $orderService,
        protected EcommerceOrderRepository $orders,
        protected EcommerceReturnRepository $returns,
        protected EcommerceRefundRepository $refunds,
        protected SalesDocumentRepository $salesDocuments,
        protected CreditNoteLines $creditNoteLines,
        protected CreditNoteService $creditNotes,
        protected CreditNoteRefunds $creditNoteRefunds,
        protected SalesDocumentRules $rules,
        protected BusinessCalendar $calendar,
        protected StoreOrderMailer $mailer,
        protected EcommerceRefundPayback $payback,
        protected EcommerceOrderDeliveries $deliveries,
        protected WorkspaceSequence $sequence,
        protected StorefrontGiftCards $giftCards,
        protected StorefrontAddress $address,
    ) {}

    /**
     * What refunding order $id would take - from its received return
     * $returnId when given: its invoice's lines with what is left of each and
     * how many the return fills in, what the order was paid and has not had
     * back, and its first payment, whose method and account money goes back by
     * - and (Phase I2b) the business's other methods it may go back by.
     *
     * @return array{order: EcommerceOrder, invoice: SalesDocument, return: ?EcommerceReturn, lines: list<array>, cash: string, payment: ?SalesPayment, methods: Collection}
     */
    public function review(Workspace $workspace, int $id, ?int $returnId): array
    {
        $order   = $this->orderService->find($workspace, $id);
        $invoice = $this->invoiceOf($workspace, $order);
        $return  = $returnId === null ? null : $this->returnOf($order, $returnId, false);
        $asked   = $return ? $this->askedOf($order, $invoice, $return) : [];
        $kinds   = $this->orderLinesOf($order, $invoice);

        if (bccomp($this->rules->creditable($invoice), '0', 2) <= 0) {
            $this->refuse("Order {$order->number}'s invoice, {$invoice->number}, has been credited in full already: there is nothing left to refund.");
        }

        return [
            'order'   => $order,
            'invoice' => $invoice,
            'return'  => $return,
            'lines'   => array_values(array_map(fn (array $left) => [
                ...$left,
                'order_line' => $kinds[$left['line']->id] ?? null,
                // Never more than is left of it: credited since, it fills in what is.
                'asked'      => Decimal::min($asked[$left['line']->id] ?? '0.000', $left['remaining_quantity']),
            ], $this->creditNoteLines->remaining($invoice))),
            'cash'    => $this->cashOf($invoice),
            // Doc 21 Phase H2e: what of its gift cards' payments stands, to go back to them first.
            'gift_cards' => $this->giftCards->standing($invoice),
            'payment' => $this->refunds->firstPaymentOf($invoice),
            'methods' => $this->payback->others($workspace, $order),
        ];
    }

    /**
     * What $lines ([{line, quantity, unit_price}]) would credit of order $id -
     * its total and tax - and what of it could go back: what is left once it
     * takes off what the order still owes, never more than it was paid.
     */
    public function quote(Workspace $workspace, int $id, array $lines): array
    {
        $invoice  = $this->invoiceOf($workspace, $this->orderService->find($workspace, $id));
        [$totals] = $this->creditNoteLines->build($invoice, $this->rows($lines));
        $over     = Decimal::max(bcsub((string) $totals['grand_total'], (string) $invoice->balance_due, 2), '0.00');

        // Doc 21 Phase H2e: to its gift cards first, what stands of their payments - then money, never more than it was paid.
        $cards    = Decimal::min($over, $this->giftCards->standing($invoice));

        return ['total' => $totals['grand_total'], 'tax_total' => $totals['tax_total'], 'gift_cards' => $cards, 'back' => Decimal::min(bcsub($over, $cards, 2), $this->cashOf($invoice))];
    }

    /**
     * $data as RefundEcommerceOrderRequest takes it: lines, reason, how it
     * goes back (METHOD, OTHER with payment_method_id and method_reason, or
     * CREDIT) and, from a return, its return_id. The order as its page shows
     * it, the refund, and (Phase I2b) the digital products whose access it
     * revoked.
     *
     * @return array{order: EcommerceOrder, refund: EcommerceRefund, revoked: list<string>}
     */
    public function refund(Workspace $workspace, User $user, int $id, array $data): array
    {
        $found  = $this->orderService->find($workspace, $id);
        $reason = trim($data['reason']);

        [$refund, $revoked] = DB::transaction(function () use ($workspace, $user, $found, $data, $reason): array {
            $order   = $this->orders->forConfirming($found, true);
            $invoice = $this->invoiceOf($workspace, $order);
            $return  = isset($data['return_id']) ? $this->returnOf($order, (int) $data['return_id'], true) : null;
            $today   = $this->today($workspace, $invoice);
            $payback = $this->payback->of($workspace, $order, $invoice, $data);

            $note = $this->creditNotes->create($workspace, $invoice->id, $user, [
                'document_date' => $today,
                'reason'        => "Refund of online order {$order->number}".($return ? " (return {$return->number})" : '').": {$reason}",
                'lines'         => $this->rows($data['lines']),
            ]);
            // Issued, as its settlement left it, with its invoice.
            $note = $this->creditNotes->issue($workspace, $note->id, $user);

            // Doc 21 Phase H2e: paid back, what its gift cards paid goes back to them first - the latest first - up to what the note
            // credits; the note read again, as giving back settled it.
            $cards = in_array($data['back'], [self::METHOD, self::OTHER], true)
                ? $this->giftCards->giveBack($workspace, $user, $order, $invoice, (string) $note->grand_total, $today, $note->number)
                : ['amount' => '0.00', 'cards' => []];
            $note  = $cards['cards'] !== [] ? ($this->salesDocuments->findFor($workspace, DocumentType::CreditNote, $note->id) ?? $note) : $note;

            // Paid back: never more than the order was paid and has not had back - (Doc 21 Phase H2e) nor than the refund leaves once
            // its gift cards had theirs, as the credit of a refund kept before takes off first what giving back left owing - the rest
            // stays as credit, or takes off what it owes.
            $left = bcsub((string) $note->grand_total, $cards['amount'], 2);
            $out  = $payback ? Decimal::min($this->rules->refundable($note), $left) : '0.00';
            $paid = bccomp($out, '0', 2) > 0 ? $this->creditNoteRefunds->refund($workspace, $note->id, $user, [
                'payment_account_id' => $payback['account_id'], 'payment_date' => $today, 'amount' => $out, 'method' => $payback['method'],
            ]) : null;
            // Read again once its refund settled it: what it keeps as credit.
            $note = $paid ? ($this->salesDocuments->findFor($workspace, DocumentType::CreditNote, $note->id) ?? $note) : $note;

            $refund = $this->refunds->create($order, [
                // Phase J2c: one that paid something back is numbered - its refund receipt's number.
                'number'              => $paid ? $this->number($order) : null,
                'ecommerce_return_id' => $return?->id,
                'credit_note_id'      => $note->id,
                'sales_payment_id'    => $paid?->id,
                'payment_account_id'  => $paid ? $payback['account_id'] : null,
                'total'               => (string) $note->grand_total,
                'refunded'            => $paid ? $out : '0.00',
                'gift_card_refunded'  => $cards['amount'],
                'gift_cards'          => $cards['cards'] ?: null,
                // Doc 21 Phase H2e: never more than it leaves - another refund's credit may stand on its note.
                'kept'                => Decimal::min((string) $note->balance_due, bcsub($left, $paid ? $out : '0.00', 2)),
                'method_name'         => $paid ? $payback['name'] : null,
                'method_type'         => $paid ? $payback['type'] : null,
                'method_reason'       => $paid ? $payback['reason'] : null,
                'reason'              => $reason,
                'created_by'          => $user->id,
            ]);

            if ($return) {
                // Phase I3: completed by its refund.
                $this->returns->update($return, ['status' => EcommerceReturn::COMPLETED, 'completed_as' => EcommerceReturn::BY_REFUND]);
            }

            // Phase I2b: a digital product whose whole line is now credited loses its access.
            $revoked = $this->deliveries->revokeRefunded($order, $user, $this->creditedInFull($order, $invoice, $data['lines']));

            $this->mailer->queue($order, EcommerceOrderEmail::REFUND_COMPLETED, $this->address->accountOrder($order), ['refund' => $refund->id]);
            ActivityLogService::record('updated', $this->described($order, $refund, $note, $return, $revoked), $order, ['source' => 'api']);

            return [$refund, $revoked];
        });

        return ['order' => $this->orderService->page($workspace, $id), 'refund' => $refund, 'revoked' => $revoked];
    }

    /**
     * Phase I2b: the order lines among $lines asked whose invoice line is now
     * credited in full - nothing of its amount left - by their ids.
     *
     * @return list<int>
     */
    private function creditedInFull(EcommerceOrder $order, SalesDocument $invoice, array $lines): array
    {
        $left       = $this->creditNoteLines->remaining($invoice);
        $orderLines = array_flip($this->invoiceLinesByOrderLine($order, $invoice));

        return array_values(array_filter(array_map(
            fn (array $line) => isset($left[(int) $line['line']]) && bccomp($left[(int) $line['line']]['remaining_amount'], '0', 2) <= 0 ? ($orderLines[(int) $line['line']] ?? null) : null,
            $lines,
        )));
    }

    /** $order's invoice, issued - a refund credits it. */
    private function invoiceOf(Workspace $workspace, EcommerceOrder $order): SalesDocument
    {
        return ($order->sales_document_id ? $this->salesDocuments->findIssuedInvoiceFor($workspace, (int) $order->sales_document_id) : null)
            ?? $this->refuse("Order {$order->number} has no issued invoice: only a confirmed order is refunded.");
    }

    /** $order's return $id, received and not yet refunded - read again locked, when $lock, so it is refunded once. */
    private function returnOf(EcommerceOrder $order, int $id, bool $lock): EcommerceReturn
    {
        $return = $this->returns->ofOrder($order, $id, $lock) ?? abort(404, 'There is no such return for this order.');

        if ($return->status !== EcommerceReturn::RECEIVED) {
            // Phase I3: completed by a replacement or a repair instead, its products went back to the customer.
            $this->refuse(match (true) {
                $return->status !== EcommerceReturn::COMPLETED            => "Only a received return is refunded: {$return->number} is {$return->status}.",
                $return->completed_as === EcommerceReturn::BY_REPLACEMENT => "Return {$return->number} was completed by a replacement: refund the order itself if something is owed.",
                $return->completed_as === EcommerceReturn::BY_REPAIR      => "Return {$return->number} was completed by a repair: refund the order itself if something is owed.",
                default                                                   => "Return {$return->number} was refunded already.",
            });
        }

        return $return;
    }

    /** What $return fills in: each product that came back, by its invoice line, how many - [invoice line id => quantity]. */
    private function askedOf(EcommerceOrder $order, SalesDocument $invoice, EcommerceReturn $return): array
    {
        $lines  = $this->invoiceLinesByOrderLine($order, $invoice);
        $asked  = [];

        foreach ($return->lines as $line) {
            /** @var EcommerceReturnLine $line */
            $invoiceLine = $lines[$line->ecommerce_order_line_id] ?? null;

            if ($invoiceLine !== null && $line->condition !== EcommerceReturn::NOT_RETURNED) {
                $asked[$invoiceLine] = bcadd($asked[$invoiceLine] ?? '0', (string) $line->quantity, 3);
            }
        }

        return $asked;
    }

    /** Each order line's invoice line - the invoice's lines are the order's, in their order: [order line id => invoice line id]. */
    private function invoiceLinesByOrderLine(EcommerceOrder $order, SalesDocument $invoice): array
    {
        $invoiceLines = $invoice->lines->values();

        return $order->lines->values()->mapWithKeys(fn (EcommerceOrderLine $line, int $at) => [$line->id => $invoiceLines->get($at)?->id])->filter()->all();
    }

    /** Each invoice line's order line, as the form names it: [invoice line id => order line]. */
    private function orderLinesOf(EcommerceOrder $order, SalesDocument $invoice): array
    {
        $orderLines = $order->lines->keyBy('id');

        return collect($this->invoiceLinesByOrderLine($order, $invoice))->mapWithKeys(fn (int $invoiceLine, int $orderLine) => [$invoiceLine => $orderLines->get($orderLine)])->all();
    }

    /** The lines asked, as the credit note takes them: [{source_line_id, quantity, unit_price}]. */
    private function rows(array $lines): array
    {
        return array_map(fn (array $line) => [
            'source_line_id' => (int) $line['line'],
            'quantity'       => bcadd((string) $line['quantity'], '0', 3),
            'unit_price'     => (string) $line['unit_price'],
        ], array_values($lines));
    }

    /** What $invoice took in money and has not paid back. */
    private function cashOf(SalesDocument $invoice): string
    {
        $cash = bcsub((string) $invoice->amount_paid, (string) $invoice->refunded_amount, 2);

        return bccomp($cash, '0', 2) > 0 ? $cash : '0.00';
    }

    /** The refund's day: the business's today - never before its invoice. */
    private function today(Workspace $workspace, SalesDocument $invoice): string
    {
        return max($this->calendar->today($workspace)->toDateString(), substr((string) $invoice->document_date, 0, 10));
    }

    /** What the order's log says of $refund. */
    private function described(EcommerceOrder $order, EcommerceRefund $refund, SalesDocument $note, ?EcommerceReturn $return, array $revoked): string
    {
        $currency = $order->currency;
        $what     = $return ? "the return {$return->number} of the order {$order->number}" : "the order {$order->number}";
        $back     = bccomp((string) $refund->refunded, '0', 2) > 0
            ? "{$currency} {$refund->refunded} paid back by {$refund->method_name}".($refund->method_reason ? " (another method: {$refund->method_reason})" : '')
            : 'nothing paid back';
        $kept     = bccomp((string) $refund->kept, '0', 2) > 0 ? ", {$currency} {$refund->kept} kept as the customer's credit" : '';
        // Doc 21 Phase H2e: what went back to the gift cards that paid it.
        $cards    = bccomp((string) $refund->gift_card_refunded, '0', 2) > 0
            ? "{$currency} {$refund->gift_card_refunded} given back to gift card ".implode(', ', array_column($refund->gift_cards ?? [], 'number')).', '
            : '';
        // Phase I2b: the digital products refunded in full, their access revoked.
        $access   = $revoked !== [] ? ', access to '.implode(', ', $revoked).' revoked' : '';

        return "Refunded {$what}: {$currency} {$refund->total} credited by {$note->number}, {$cards}{$back}{$kept}{$access} - {$refund->reason}";
    }

    /** Phase J2c: the next number of the business's refund receipts, RF-00001 on - one taken already skipped. */
    private function number(EcommerceOrder $order): string
    {
        do {
            $number = EcommerceRefund::NUMBER_PREFIX.sprintf('%05d', $this->sequence->next($order->workspace_id, EcommerceRefund::NUMBER_SEQUENCE));
        } while ($this->refunds->numberTaken($order, $number));

        return $number;
    }
}
