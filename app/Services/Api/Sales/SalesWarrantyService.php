<?php

namespace App\Services\Api\Sales;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\Item;
use App\Models\User\SalesDocument;
use App\Models\User\SalesDocumentLine;
use App\Models\User\Workspace;
use App\Repositories\User\SalesDocumentRepository;
use App\Services\Shared\ActivityLogService;
use Illuminate\Validation\ValidationException;

/**
 * The day a warranty sold on an invoice starts, where its item leaves that to
 * be entered - the start rule "Manual Activation Date" (Doc 04 section 15).
 * It goes with the warranty the invoice's line kept as it was issued, so the
 * item and other invoices are left alone.
 */
class SalesWarrantyService
{
    use RefusesConflicts;

    public function __construct(
        protected SalesDocumentService $salesDocumentService,
        protected SalesDocumentRepository $salesDocumentRepository,
    ) {}

    /** $date null takes the day off again. $part is which of a combo's warranties, by its place on the line. */
    public function start(Workspace $workspace, int $invoiceId, int $lineId, ?string $date, ?int $part): SalesDocument
    {
        $invoice = $this->salesDocumentService->find($workspace, DocumentType::Invoice, $invoiceId);
        $line    = $invoice->lines->firstWhere('id', $lineId) ?? abort(404, 'Line not found.');

        if ($invoice->status !== SalesDocumentStatus::Issued) {
            $this->refuse('A warranty starts once its invoice is issued.');
        }

        if ($date !== null && $date < $invoice->document_date) {
            throw ValidationException::withMessages(['activated_on' => "A warranty cannot start before its invoice, dated {$invoice->document_date}."]);
        }

        $this->salesDocumentRepository->updateLine($line, ['warranty' => $this->started($line, $date, $part)]);

        ActivityLogService::record('updated', $date
            ? "Set the warranty of {$line->name} on invoice {$invoice->number} to start on {$date}"
            : "Took the start date off the warranty of {$line->name} on invoice {$invoice->number}", $invoice, ['source' => 'api']);

        return $this->salesDocumentService->find($workspace, DocumentType::Invoice, $invoiceId);
    }

    /** The line's warranty with the day on it - for a combo, on the component that is number $part. */
    private function started(SalesDocumentLine $line, ?string $date, ?int $part): array
    {
        $warranty = $line->warranty ?? [];
        $one      = array_is_list($warranty) ? $warranty[$part ?? 0] ?? null : $warranty;

        if (($one['start_rule'] ?? null) !== Item::WARRANTY_BY_HAND) {
            $this->refuse('This warranty starts by itself: its item does not leave the date to be entered.');
        }

        $one = array_filter([...$one, 'activated_on' => $date], fn (mixed $value, string $key) => $key !== 'activated_on' || $value !== null, ARRAY_FILTER_USE_BOTH);

        return array_is_list($warranty) ? array_replace($warranty, [$part ?? 0 => $one]) : $one;
    }
}
