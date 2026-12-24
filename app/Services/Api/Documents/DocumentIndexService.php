<?php

namespace App\Services\Api\Documents;

use App\Enums\DocumentType;
use App\Enums\ExpenseStatus;
use App\Enums\PurchaseStatus;
use App\Models\User\EcommerceFulfilment;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceRefund;
use App\Models\User\EcommerceReturn;
use App\Models\User\Expense;
use App\Models\User\PosReturn;
use App\Models\User\Purchase;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\DocumentIndexRepository;
use App\Services\Purchases\PurchaseRules;
use App\Services\Sales\SalesDocumentRules;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\ListFile;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Documents page (Doc 06): one index of the transaction documents the
 * business's apps keep - never a copy of them. Each row opens its source
 * record; nothing here changes a document (section 10). An app turned off
 * keeps its documents listed, read-only (section 19). Only the kinds the
 * user's role may view are listed (Doc 12), so each row opens - with its
 * total and balance only for those whose app's values they may see.
 */
class DocumentIndexService
{
    public function __construct(
        protected DocumentIndexRepository $documentIndexRepository,
        protected SalesDocumentRules $salesDocumentRules,
        protected PurchaseRules $purchaseRules,
        protected BusinessCalendar $businessCalendar,
        protected WorkspaceAccess $access,
    ) {}

    /** $filters are validated (see ListDocumentsRequest). */
    public function list(Workspace $workspace, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->documentIndexRepository->paginateFor($workspace, $this->scoped($workspace, $filters), $perPage, $this->today($workspace), $this->types());
    }

    public function today(Workspace $workspace): string
    {
        return $this->businessCalendar->today($workspace)->toDateString();
    }

    /** The business's time zone: an online order's day is when it was placed there (Doc 19 Phase J2a). */
    public function timezone(Workspace $workspace): string
    {
        return $this->businessCalendar->timezone($workspace);
    }

    /** The app each family's documents come from, by family: "Sales Lite", or "Sales" once it is off. */
    public function sources(Workspace $workspace): array
    {
        $apps = WorkspaceApps::for($workspace);

        return [
            'sales'     => $apps->row('sales')?->app?->name ?? 'Sales',
            'purchases' => $apps->row('purchases')?->app?->name ?? 'Purchases',
            'expenses'  => $apps->row('expenses')?->app?->name ?? 'Expenses',
            // Doc 18 Phase G3: POS's sales receipts, invoices, credit notes and refund receipts.
            'pos'       => $apps->row('pos')?->app?->name ?? 'Point of Sale',
            // Doc 19 Phase J2a: eCommerce's orders, and their invoices and credit notes.
            'ecommerce' => $apps->row('ecommerce')?->app?->name ?? 'eCommerce',
        ];
    }

    /** The list as the page shows it, whole, in the file format chosen (Doc 06 section 9: Export List). */
    public function export(Workspace $workspace, array $filters): StreamedResponse
    {
        $today    = $this->today($workspace);
        $sources  = $this->sources($workspace);
        $timezone = $this->timezone($workspace);
        $types    = $this->types();
        $count    = $this->documentIndexRepository->countFor($workspace, $this->scoped($workspace, $filters), $today, $types);

        ActivityLogService::record('exported', "Exported {$count} documents", $workspace, [
            'source'  => 'api',
            'filters' => array_filter($filters, fn ($value) => $value !== null && $value !== ''),
        ]);

        $rows = (function () use ($workspace, $filters, $today, $sources, $timezone, $types) {
            foreach ($this->documentIndexRepository->lazyFor($workspace, $this->scoped($workspace, $filters), $today, $types) as $document) {
                yield $this->csvRow($document, $today, $sources, $timezone);
            }
        })();

        return ListFile::download($filters['format'] ?? null, "documents-{$today}", [
            'Date', 'Number', 'Type', 'Contact', 'Source Application', 'Status', 'Payment Status', 'Total', 'Currency', 'Balance Due', 'Location',
        ], $rows, ['Date' => 'date', 'Total' => 'money', 'Balance Due' => 'money']);
    }

    /**
     * The kinds of document the user's role may view, of those the index lists.
     *
     * @return list<DocumentType>
     */
    private function types(): array
    {
        return $this->access->viewable([...array_values(DocumentType::KINDS), DocumentType::Purchase, DocumentType::Expense]);
    }

    /**
     * $filters kept to what the user may see (Doc 12): their locations, and
     * a search by amount only among the apps whose values they may see.
     */
    private function scoped(Workspace $workspace, array $filters): array
    {
        $timezone = $this->timezone($workspace);

        return [
            ...$filters,
            'location_ids' => $this->access->locations(),
            // Doc 18 Phase G3: POS's refund receipts, for whoever may view its returns.
            'refund_receipts' => $this->access->can('pos.returns.view'),
            // Doc 19 Phase J2a: eCommerce's orders, for whoever may view them - placed within the days asked for, in the business's time.
            'ecommerce_orders' => $this->access->can('ecommerce.orders.view'),
            'utc_from'  => isset($filters['date_from']) ? CarbonImmutable::parse($filters['date_from'], $timezone)->startOfDay()->utc() : null,
            'utc_to'    => isset($filters['date_to']) ? CarbonImmutable::parse($filters['date_to'], $timezone)->endOfDay()->utc() : null,
            'values'       => ['sales' => $this->access->seesValues('sales'), 'purchases' => $this->access->seesValues('purchases'), 'expenses' => $this->access->seesValues('expenses')],
        ];
    }

    /** $amount, while the user may see $family's values (Doc 12 section 14) - blank otherwise. */
    private function shown(string $family, string $amount): string
    {
        return $this->access->seesValues($family) ? $amount : '';
    }

    private function csvRow(SalesDocument|Purchase|Expense|PosReturn|EcommerceOrder|EcommerceReturn|EcommerceFulfilment|EcommerceRefund $document, string $today, array $sources, string $timezone): array
    {
        // Doc 19 Phase J2c: a refund's receipt - what went back, by the day it was made.
        if ($document instanceof EcommerceRefund) {
            return [
                $document->created_at?->copy()->setTimezone($timezone)->toDateString(),
                $document->number,
                'Refund Receipt',
                $document->order->customer['name'] ?? $document->order->contact?->name ?? '',
                $sources['ecommerce'] ?? '',
                ucwords(str_replace('_', ' ', $document->payment?->status ?? 'completed')),
                '',
                (string) $document->refunded,
                $document->currency,
                '',
                $document->order->location?->name ?? '',
            ];
        }

        // Doc 19 Phase J2b: an online order's return or a shipment's packing slip - its order's customer and location, no total.
        if ($document instanceof EcommerceReturn || $document instanceof EcommerceFulfilment) {
            $order = $document->order;

            return [
                $document instanceof EcommerceReturn ? $document->created_at?->copy()->setTimezone($timezone)->toDateString() : $document->fulfilled_on?->toDateString(),
                $document instanceof EcommerceReturn ? $document->number : "{$order->number}/{$document->sequence}",
                $document instanceof EcommerceReturn ? 'Return' : 'Packing Slip',
                $order->customer['name'] ?? $order->contact?->name ?? '',
                $sources['ecommerce'] ?? '',
                ucwords(str_replace('_', ' ', $document->status)),
                '',
                '',
                $order->currency,
                '',
                $order->location?->name ?? '',
            ];
        }

        // Doc 19 Phase J2a: an online order, by the day it was placed - its total shown, as on the Orders page.
        if ($document instanceof EcommerceOrder) {
            return [
                $document->placed_at?->setTimezone($timezone)->toDateString() ?? '',
                $document->number,
                'eCommerce Order',
                $document->customer['name'] ?? $document->contact?->name ?? '',
                $sources['ecommerce'] ?? '',
                ucwords(str_replace('_', ' ', $document->status)),
                ucwords(str_replace('_', ' ', $document->payment_status)),
                (string) $document->grand_total,
                $document->currency,
                '',
                $document->location?->name ?? '',
            ];
        }

        // Doc 18 Phase G3: a POS return's refund receipt.
        if ($document instanceof PosReturn) {
            return [
                $document->creditNote?->document_date ?? '',
                $document->number,
                'Refund Receipt',
                $document->contact?->name ?? '',
                $sources['pos'] ?? '',
                ucfirst($document->refund_status),
                '',
                $this->shown('sales', (string) $document->total),
                $document->currency,
                '',
                $document->location?->name ?? '',
            ];
        }

        if ($document instanceof Expense) {
            return [
                $document->document_date,
                $document->number ?? 'Draft',
                'Expense',
                $document->payeeName() ?? '',
                $sources['expenses'] ?? '',
                $document->status->label(),
                ucwords(str_replace('_', ' ', (string) $document->payment_status)),
                $this->shown('expenses', (string) $document->grand_total),
                $document->currency,
                $document->status === ExpenseStatus::Recorded ? $this->shown('expenses', (string) $document->balance_due) : '',
                $document->location?->name ?? '',
            ];
        }

        if ($document instanceof Purchase) {
            return [
                $document->document_date,
                $document->number ?? 'Draft',
                'Purchase',
                $document->supplier_snapshot['name'] ?? $document->contact?->name ?? '',
                $sources['purchases'] ?? '',
                $document->status->label(),
                ucwords(str_replace('_', ' ', (string) $document->payment_status)),
                $this->shown('purchases', (string) $document->grand_total),
                $document->currency,
                $document->status === PurchaseStatus::Recorded ? $this->shown('purchases', (string) $document->balance_due) : '',
                $document->location?->name ?? '',
            ];
        }

        return [
            $document->document_date,
            $document->number ?? 'Draft',
            $document->type->label(),
            $document->customer_snapshot['name'] ?? $document->contact?->name ?? '',
            // As the page names it: POS's (Doc 18 Phase G3) and eCommerce's (Doc 19 Phase J2a) by their app.
            match (true) {
                $document->posOrder !== null || $document->posReturn !== null             => $sources['pos'] ?? '',
                $document->ecommerceOrder !== null || $document->ecommerceRefund !== null => $sources['ecommerce'] ?? '',
                default                                                                   => $sources[$document->type->family()] ?? '',
            },
            ucfirst($this->salesDocumentRules->status($document, $today)),
            ucwords(str_replace('_', ' ', (string) $document->payment_status)),
            $this->shown('sales', (string) $document->grand_total),
            $document->currency,
            $this->salesDocumentRules->holdsBalance($document) ? $this->shown('sales', (string) $document->balance_due) : '',
            $document->location?->name ?? '',
        ];
    }
}
