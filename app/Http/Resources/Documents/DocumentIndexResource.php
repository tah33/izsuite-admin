<?php

namespace App\Http\Resources\Documents;

use App\Enums\ExpenseStatus;
use App\Enums\PurchaseStatus;
use App\Http\Resources\Concerns\HidesValues;
use App\Models\User\EcommerceFulfilment;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceRefund;
use App\Models\User\EcommerceReturn;
use App\Models\User\Expense;
use App\Models\User\PosReturn;
use App\Models\User\Purchase;
use App\Services\Expenses\ExpenseRules;
use App\Services\Purchases\PurchaseRules;
use App\Services\Sales\SalesDocumentRules;
use App\Services\Shared\AllowedActions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A row of the Documents page (Doc 06 section 4): what it is, where it came
 * from and where it stands - status and payment status apart (section 7) -
 * its total in its own currency, and its balance where it has one. `kind`
 * is the address of its source record: /sales/invoices/12 - or
 * "purchases", /purchases/7, or "expenses", /expenses/3. `actions` and
 * `delivery` are what its source record allows now (section 9) - the page
 * opens that record to do them. A purchase or an expense is sent nowhere;
 * an expense's contact is its payee. Expects contact, location and - for a
 * credit note - source loaded. Its total and balance are empty for a user
 * without its app's Values. `reference` is what its app knows it by: a POS
 * document's order, register and session (Doc 18 Phase G3), an online
 * order's storefront, or its invoice's and credit note's order (Doc 19 Phase
 * J2a) - "kind" ecommerce-orders, /ecommerce/orders/5, its day the one it was
 * placed on in the business's $timezone. Phase J2b: an online order's return
 * and a shipment's packing slip, each with its `order_id`, and no total;
 * Phase J2c, a refund's receipt, its total what went back.
 */
class DocumentIndexResource extends JsonResource
{
    use HidesValues;

    /** What a user without the app's Values does not see (Doc 12 section 14). */
    private const VALUES = ['grand_total', 'balance_due'];

    /** @param  array<string, string>  $sources  the app each family comes from */
    public function __construct($resource, private string $today, private array $sources, private string $timezone = 'UTC')
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        if ($this->resource instanceof Purchase) {
            return $this->purchase();
        }

        if ($this->resource instanceof Expense) {
            return $this->expense();
        }

        if ($this->resource instanceof PosReturn) {
            return $this->refundReceipt();
        }

        if ($this->resource instanceof EcommerceOrder) {
            return $this->onlineOrder();
        }

        // Doc 19 Phase J2b.
        if ($this->resource instanceof EcommerceReturn) {
            return $this->ofOrder([
                'kind'          => 'ecommerce-returns',
                'number'        => $this->number,
                'document_date' => $this->created_at?->copy()->setTimezone($this->timezone)->toDateString(),
                'reference'     => implode(' · ', array_filter([$this->order->number, $this->order->storefront?->name])),
                'status'        => $this->status,
            ]);
        }

        if ($this->resource instanceof EcommerceFulfilment) {
            return $this->ofOrder([
                'kind'          => 'ecommerce-shipments',
                'number'        => "{$this->order->number}/{$this->sequence}",
                'document_date' => $this->fulfilled_on?->toDateString(),
                'reference'     => implode(' · ', array_filter([$this->order->storefront?->name, $this->carrier, $this->tracking_number])),
                'status'        => $this->status,
            ]);
        }

        // Doc 19 Phase J2c: a refund's receipt - what went back, its payment's state.
        if ($this->resource instanceof EcommerceRefund) {
            return $this->ofOrder([
                'kind'          => 'ecommerce-refund-receipts',
                'number'        => $this->number,
                'document_date' => $this->created_at?->copy()->setTimezone($this->timezone)->toDateString(),
                'reference'     => implode(' · ', array_filter([$this->return?->number, $this->order->number, $this->order->storefront?->name])),
                'status'        => $this->payment?->status ?? 'completed',
                'grand_total'   => (string) $this->refunded,
                'currency'      => $this->currency,
            ]);
        }

        $rules = app(SalesDocumentRules::class);
        $order = $this->ecommerceOrder ?? $this->ecommerceRefund?->order;

        return $this->hideValues('sales', [
            'id'             => $this->id,
            'kind'           => $this->type->kind(),
            'number'         => $this->number,
            'revision'       => $this->revision,
            'document_date'  => $this->document_date,
            'contact'        => $this->customer_snapshot['name'] ?? $this->contact?->name,
            'source'         => match (true) {
                $this->pos() !== null => $this->sources['pos'] ?? 'Point of Sale',
                $order !== null       => $this->sources['ecommerce'] ?? 'eCommerce',
                default               => $this->sources[$this->type->family()] ?? null,
            },
            // Doc 18 Phase G3: what it is at POS, and its POS order, register and session - or Doc 19 Phase J2a, its online order's.
            'pos'            => $this->pos(),
            'reference'      => $this->posReference() ?? ($order ? implode(' · ', array_filter([$this->ecommerceRefund?->return?->number, $order->number, $order->storefront?->name])) : null),
            'status'         => $rules->status($this->resource, $this->today),
            'payment_status' => $this->payment_status,
            'overdue'        => $rules->overdue($this->resource, $this->today),
            'grand_total'    => $this->grand_total,
            'currency'       => $this->currency,
            'balance_due'    => $rules->holdsBalance($this->resource) ? $this->balance_due : null,
            'location'       => $this->location?->name,
            'actions'        => app(AllowedActions::class)->sales($this->type, $rules->actions($this->resource, $this->today)),
            'delivery'       => app(AllowedActions::class)->delivery($this->type, $rules->delivery($this->resource, $this->today)),
        ], self::VALUES);
    }

    /** What a sales document is at POS (Doc 18 Phase G3) - its sales receipt, its formal invoice, a return's credit note - or null. */
    private function pos(): ?string
    {
        return match (true) {
            $this->posOrder !== null  => $this->posOrder->invoiced_at ? 'invoice' : 'sales_receipt',
            $this->posReturn !== null => 'credit_note',
            default                  => null,
        };
    }

    /** Its POS order, register and session: "R1-00001 · Front Counter (R1) · S-00001" - a return's naming itself first. */
    private function posReference(): ?string
    {
        $pos = $this->posOrder ?? $this->posReturn;

        if ($pos === null) {
            return null;
        }

        return implode(' · ', array_filter([
            $pos === $this->posReturn ? $pos->number : null,
            $pos === $this->posReturn ? $pos->order?->number : ($this->posOrder->invoiced_at ? $pos->number : null),
            $pos->register ? "{$pos->register->name} ({$pos->register->code})" : null,
            $pos->session?->number,
        ]));
    }

    /** A POS return as its refund receipt (Doc 18 Phase G3): it opens on the Returns and Refunds page; it has no actions of its own. */
    private function refundReceipt(): array
    {
        return $this->hideValues('sales', [
            'id'             => $this->id,
            'kind'           => 'pos-refund-receipts',
            'number'         => $this->number,
            'revision'       => 0,
            'document_date'  => $this->creditNote?->document_date,
            'contact'        => $this->contact?->name,
            'source'         => $this->sources['pos'] ?? 'Point of Sale',
            'pos'            => 'refund_receipt',
            'reference'      => implode(' · ', array_filter([$this->order?->number, $this->register ? "{$this->register->name} ({$this->register->code})" : null, $this->session?->number])),
            'status'         => $this->refund_status,
            'payment_status' => null,
            'overdue'        => false,
            'grand_total'    => (string) $this->total,
            'currency'       => $this->currency,
            'balance_due'    => null,
            'location'       => $this->location?->name,
            'actions'        => [],
            'delivery'       => [],
        ], self::VALUES);
    }

    /**
     * An online order as a document of its own (Doc 19 Phase J2a): it opens
     * on its page, with no actions here. Its total is shown as the Orders
     * page shows it, to whoever may view orders.
     */
    private function onlineOrder(): array
    {
        return [
            'id'             => $this->id,
            'kind'           => 'ecommerce-orders',
            'number'         => $this->number,
            'revision'       => 0,
            'document_date'  => $this->placed_at?->setTimezone($this->timezone)->toDateString(),
            'contact'        => $this->customer['name'] ?? $this->contact?->name,
            'source'         => $this->sources['ecommerce'] ?? 'eCommerce',
            'pos'            => null,
            'reference'      => $this->storefront?->name,
            'status'         => $this->status,
            'payment_status' => $this->payment_status,
            'overdue'        => false,
            'grand_total'    => (string) $this->grand_total,
            'currency'       => $this->currency,
            'balance_due'    => null,
            'location'       => $this->location?->name,
            'actions'        => [],
            'delivery'       => [],
        ];
    }

    /**
     * An online order's return or a shipment's packing slip (Doc 19 Phase
     * J2b) - or a refund's receipt (J2c) - $row its own: its order's customer
     * and location, eCommerce, and the order it opens on. No actions here; a
     * total only on a refund receipt, what went back.
     */
    private function ofOrder(array $row): array
    {
        $order = $this->order;

        return [
            'id'             => $this->id,
            'revision'       => 0,
            'contact'        => $order->customer['name'] ?? $order->contact?->name,
            'source'         => $this->sources['ecommerce'] ?? 'eCommerce',
            'pos'            => null,
            'payment_status' => null,
            'overdue'        => false,
            'grand_total'    => null,
            'currency'       => $order->currency,
            'balance_due'    => null,
            'location'       => $order->location?->name,
            'actions'        => [],
            'delivery'       => [],
            'order_id'       => $order->id,
            ...$row,
        ];
    }

    private function purchase(): array
    {
        $rules = app(PurchaseRules::class);

        return $this->hideValues('purchases', [
            'id'             => $this->id,
            'kind'           => 'purchases',
            'number'         => $this->number,
            'revision'       => 0,
            'document_date'  => $this->document_date,
            'contact'        => $this->supplier_snapshot['name'] ?? $this->contact?->name,
            'source'         => $this->sources['purchases'] ?? null,
            'status'         => $this->status->value,
            'payment_status' => $this->payment_status,
            'overdue'        => $rules->overdue($this->resource, $this->today),
            'grand_total'    => $this->grand_total,
            'currency'       => $this->currency,
            'balance_due'    => $this->status === PurchaseStatus::Recorded ? $this->balance_due : null,
            'location'       => $this->location?->name,
            'actions'        => app(AllowedActions::class)->record('purchases.purchases', $rules->actions($this->resource)),
            'delivery'       => [],
        ], self::VALUES);
    }

    private function expense(): array
    {
        $rules = app(ExpenseRules::class);

        return $this->hideValues('expenses', [
            'id'             => $this->id,
            'kind'           => 'expenses',
            'number'         => $this->number,
            'revision'       => 0,
            'document_date'  => $this->document_date,
            'contact'        => $this->resource->payeeName(),
            'source'         => $this->sources['expenses'] ?? null,
            'status'         => $this->status->value,
            'payment_status' => $this->payment_status,
            'overdue'        => $rules->overdue($this->resource, $this->today),
            'grand_total'    => $this->grand_total,
            'currency'       => $this->currency,
            'balance_due'    => $this->status === ExpenseStatus::Recorded ? $this->balance_due : null,
            'location'       => $this->location?->name,
            'actions'        => app(AllowedActions::class)->record('expenses.expenses', $rules->actions($this->resource)),
            'delivery'       => [],
        ], self::VALUES);
    }
}
