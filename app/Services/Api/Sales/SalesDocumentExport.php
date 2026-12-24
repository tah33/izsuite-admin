<?php

namespace App\Services\Api\Sales;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\SalesDocumentRepository;
use App\Services\Sales\SalesDocumentRules;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\WorkspaceAccess;
use App\Support\ListFile;
use Closure;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A sales list as a CSV file (Doc 08 section 23, Doc 16 section 16.27): every
 * document its search and filters let through, at the locations the role works
 * at, with what the kind's list shows. It takes a permission of its own,
 * beside the kind's View (RoutePermissions).
 */
class SalesDocumentExport
{
    /** The headings over dates and amounts, for an Excel file. */
    private const TYPES = [
        'Date'        => 'date',
        'Expires'     => 'date',
        'Due Date'    => 'date',
        'Total'       => 'money',
        'Amount Paid' => 'money',
        'Balance Due' => 'money',
        'Credit Left' => 'money',
    ];

    public function __construct(
        protected SalesDocumentRepository $salesDocumentRepository,
        protected SalesDocumentService $salesDocumentService,
        protected SalesDocumentRules $salesDocumentRules,
        protected WorkspaceAccess $access,
    ) {}

    public function download(Workspace $workspace, DocumentType $type, array $filters): StreamedResponse
    {
        $today   = $this->salesDocumentService->today($workspace);
        $columns = $this->columns($type, $today);
        $rows    = $this->salesDocumentRepository
            ->lazyFor($workspace, $type, [...$filters, 'location_ids' => $this->access->locations()], $today)
            ->map(fn (SalesDocument $document) => array_map(fn (Closure $value) => $value($document), array_values($columns)));

        ActivityLogService::record('exported', 'Exported '.Str::lower(Str::plural($type->label())), $workspace, ['source' => 'api']);

        return ListFile::download($filters['format'] ?? null, "{$type->kind()}-{$today}", array_keys($columns), $rows, self::TYPES);
    }

    /**
     * Each heading of the kind's file, and what a document has under it.
     *
     * @return array<string, Closure(SalesDocument): mixed>
     */
    private function columns(DocumentType $type, string $today): array
    {
        $offer   = in_array($type, [DocumentType::Quotation, DocumentType::Proforma], true);
        $order   = $type === DocumentType::SalesOrder;
        $invoice = $type === DocumentType::Invoice;
        $credit  = $type === DocumentType::CreditNote;
        // Paid, or credited, only once it is issued: a draft's and a void one's is no status.
        $settled = fn (SalesDocument $document) => $document->status === SalesDocumentStatus::Issued ? Str::headline((string) $document->payment_status) : '';

        return array_filter([
            'Date'            => fn (SalesDocument $document) => $document->document_date,
            'Number'          => fn (SalesDocument $document) => $document->number ?? 'Draft',
            'Revision'        => $offer || $order ? fn (SalesDocument $document) => $document->revision ?: '' : null,
            'Invoice'         => $credit ? fn (SalesDocument $document) => $document->source?->number : null,
            'Customer'        => fn (SalesDocument $document) => $document->customer_snapshot['name'] ?? $document->contact?->name,
            'Reference'       => fn (SalesDocument $document) => $document->customer_reference,
            'Status'          => fn (SalesDocument $document) => Str::headline($this->salesDocumentRules->status($document, $today)),
            'Payment Status'  => $invoice ? $settled : null,
            'Overdue'         => $invoice ? fn (SalesDocument $document) => $this->salesDocumentRules->overdue($document, $today) ? 'Overdue' : '' : null,
            'Credit Status'   => $credit ? $settled : null,
            'Delivery Status' => $order ? fn (SalesDocument $document) => Str::headline((string) $document->delivery_status) : null,
            'Invoice Status'  => $order ? fn (SalesDocument $document) => Str::headline((string) $document->invoice_status) : null,
            'Expires'         => $offer ? fn (SalesDocument $document) => $document->expiry_date : null,
            'Due Date'        => $invoice ? fn (SalesDocument $document) => $document->due_date : null,
            'Currency'        => fn (SalesDocument $document) => $document->currency,
            'Total'           => fn (SalesDocument $document) => $document->grand_total,
            'Amount Paid'     => $invoice ? fn (SalesDocument $document) => $document->amount_paid : null,
            'Balance Due'     => $invoice ? fn (SalesDocument $document) => $document->balance_due : null,
            'Credit Left'     => $credit ? fn (SalesDocument $document) => $document->balance_due : null,
            'Location'        => fn (SalesDocument $document) => $document->location?->name,
        ]);
    }
}
