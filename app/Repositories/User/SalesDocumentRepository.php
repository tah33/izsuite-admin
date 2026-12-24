<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\Contact;
use App\Models\User\Item;
use App\Models\User\Location;
use App\Models\User\SalesDocument;
use App\Models\User\SalesDocumentLine;
use App\Models\User\SalesDocumentRevision;
use App\Models\User\TaxRate;
use App\Models\User\Workspace;
use App\Support\Decimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\LazyCollection;

/**
 * Sales documents belong to one business and are of one type. Every lookup is
 * scoped to both, so another business's document - or an invoice asked for as
 * a quotation - is simply not found.
 *
 * Statuses are filtered as the page shows them: a draft or sent quotation or
 * proforma past its expiry date counts as expired, so $today is passed in.
 */
class SalesDocumentRepository
{
    /**
     * What a document's page shows with it: an invoice its payments and credit
     * notes, a credit note its refunds and - for what it may still refund -
     * what its invoice was paid.
     */
    private const SHOWN_WITH = [
        'lines', 'contact', 'location:id,name',
        'couponRedemption:id,sales_document_id,code',
        'referral:id,sales_document_id,code,status,referrer_contact_id', 'referral.referrer:id,name',
        'source:id,type,number,status,amount_paid,refunded_amount',
        'conversions:id,source_id,type,number,status',
        'creditNotes:id,source_id,type,number,status,document_date,grand_total,applied_amount,refunded_amount,balance_due,payment_status',
        'payments.account:id,name,currency',
        'activeLink', 'emails.sender:id,first_name,last_name',
        'sourceApp:id,name', 'creator:id,first_name,last_name',
        // The CRM opportunity it was made from, and who sees that (Doc 17 Phase F1).
        'opportunity:id,name,owner_id,sales_team_id,location_id',
        // What the customer did through its link (Doc 16 Phase G2).
        'customerResponses',
    ];

    public function paginateFor(Workspace $workspace, DocumentType $type, array $filters, int $perPage, string $today): LengthAwarePaginator
    {
        return $this->listOf($workspace, $type, $filters, $today)->paginate($perPage);
    }

    /** Everything the filters let through, read a few hundred at a time - for an export. */
    public function lazyFor(Workspace $workspace, DocumentType $type, array $filters, string $today): LazyCollection
    {
        return $this->listOf($workspace, $type, $filters, $today)->lazy(500);
    }

    /** The kind's list, searched and filtered, newest first. */
    private function listOf(Workspace $workspace, DocumentType $type, array $filters, string $today): Builder
    {
        return SalesDocument::query()
            ->where('workspace_id', $workspace->id)
            ->where('type', $type->value)
            ->listed()
            // A credit note's invoice with what its refund needs (SalesDocumentRules::refundable) - and the app each was made in: a POS sale's is Point of Sale (Doc 18 Phase C2).
            ->with(['contact:id,name', 'location:id,name', 'source:id,number,amount_paid,refunded_amount', 'sourceApp:id,family_key'])
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', "%{$search}%")
                ->orWhere('customer_reference', 'like', "%{$search}%")
                ->orWhere('sales_reference', 'like', "%{$search}%")
                ->orWhereHas('contact', fn (Builder $query) => $query->where('name', 'like', "%{$search}%"))))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $this->whereStatus($query, $type, $status, $today))
            ->when($filters['payment_status'] ?? null, fn (Builder $query, string $status) => $status === 'outstanding'
                ? $query->where('status', SalesDocumentStatus::Issued->value)->where('balance_due', '>', 0)
                : $query->where('payment_status', $status))
            ->when(filter_var($filters['overdue'] ?? false, FILTER_VALIDATE_BOOLEAN), fn (Builder $query) => $query
                ->where('status', SalesDocumentStatus::Issued->value)
                ->where('due_date', '<', $today)
                ->where('balance_due', '>', 0))
            ->when($filters['contact_id'] ?? null, fn (Builder $query, $id) => $query->where('contact_id', $id))
            ->when($filters['location_id'] ?? null, fn (Builder $query, $id) => $query->where('location_id', $id))
            ->atLocations($filters['location_ids'] ?? null)
            ->when($filters['currency'] ?? null, fn (Builder $query, string $currency) => $query->where('currency', $currency))
            ->when($filters['date_from'] ?? null, fn (Builder $query, string $date) => $query->where('document_date', '>=', $date))
            ->when($filters['date_to'] ?? null, fn (Builder $query, string $date) => $query->where('document_date', '<=', $date))
            ->orderByDesc('document_date')
            ->orderByDesc('id');
    }

    /** When the document became the version it is now: its last earlier version was put away then (Doc 08 section 12). */
    public function revisedAt(SalesDocument $document): ?Carbon
    {
        return $document->revisions()->reorder()->latest('revision')->first(['id', 'created_at'])?->created_at;
    }

    public function findFor(Workspace $workspace, DocumentType $type, int $id): ?SalesDocument
    {
        return $workspace->salesDocuments()->where('type', $type->value)->with(self::SHOWN_WITH)->find($id);
    }

    /**
     * Document $id, of one of $types, with its lines and customer (Doc 20
     * Phase I2b: the quotation or sales order a subscription is made from).
     *
     * @param  list<DocumentType>  $types
     */
    public function findOfTypes(Workspace $workspace, array $types, int $id): ?SalesDocument
    {
        return $workspace->salesDocuments()->whereIn('type', array_map(fn (DocumentType $type) => $type->value, $types))->with(['lines', 'contact'])->find($id);
    }

    /** Read again after a save, with what its page shows. */
    /**
     * The documents of $types (DocumentType values) for the contact, or made
     * from the CRM opportunity, that $where names - ['contact_id' => 7] or
     * ['opportunity_id' => 3] - at $locationIds (null: any), the newest
     * first, each with who made it and who confirmed it (Doc 17 Phases E3
     * and F1).
     *
     * @param  array<string, int>  $where
     * @param  list<string>  $types
     * @param  list<int>|null  $locationIds
     */
    public function madeFor(Workspace $workspace, array $where, array $types, ?array $locationIds, int $limit): Collection
    {
        if ($types === []) {
            return new Collection;
        }

        return SalesDocument::query()
            ->where('workspace_id', $workspace->id)
            ->where($where)
            ->whereIn('type', $types)
            ->listed()
            ->atLocations($locationIds)
            ->with(['creator:id,first_name,last_name', 'confirmer:id,first_name,last_name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    public function loadShown(SalesDocument $document): SalesDocument
    {
        return $document->load(self::SHOWN_WITH);
    }

    /** With what its PDF shows - for one drawn away from its page: an email, a secure link. */
    public function loadForPdf(SalesDocument $document): SalesDocument
    {
        return $document->load(['lines', 'contact', 'location:id,name', 'source:id,type,number', 'posOrder:id,sales_document_id,number', 'couponRedemption:id,sales_document_id,code']);
    }

    /** With its customer and its location whole - what issuing keeps of them (Doc 20 Phase C1's recurring invoices). */
    public function loadParties(SalesDocument $document): SalesDocument
    {
        return $document->load(['contact', 'location']);
    }

    /** Its lines with the rates their taxes came from, as those are now. */
    public function loadLineTaxes(SalesDocument $document): SalesDocument
    {
        return $document->load('lines.taxRate');
    }

    /** Its lines with their items' types and invoice policies - a sales order's, for what is to be delivered and invoiced (SalesOrderProgress, SalesOrderInvoicing). */
    public function loadLineItems(SalesDocument $document): SalesDocument
    {
        return $document->load('lines.item:id,type,invoice_policy');
    }

    /** An invoice's issued credit notes, in the order they were issued - the order they settle it in. */
    public function issuedCreditNotesOf(SalesDocument $invoice): Collection
    {
        return SalesDocument::query()
            ->where('source_id', $invoice->id)
            ->where('type', DocumentType::CreditNote->value)
            ->where('status', SalesDocumentStatus::Issued->value)
            ->orderBy('issued_at')
            ->orderBy('id')
            ->get();
    }

    /** The lines of $invoice's issued credit notes - what each invoice line has been credited already. */
    public function creditedLinesOf(SalesDocument $invoice): Collection
    {
        return SalesDocumentLine::query()
            ->whereIn('source_line_id', $invoice->lines->pluck('id'))
            ->whereHas('document', fn (Builder $query) => $query
                ->where('type', DocumentType::CreditNote->value)
                ->where('status', SalesDocumentStatus::Issued->value))
            ->get(['id', 'source_line_id', 'quantity', 'amount']);
    }

    /** Doc 21 Phase H2g: $invoice's lines of an item of the kind Gift Card, in order. */
    public function giftCardLinesOf(SalesDocument $invoice): Collection
    {
        return SalesDocumentLine::query()
            ->where('sales_document_id', $invoice->id)
            ->whereIn('item_id', Item::query()->select('id')->where('workspace_id', $invoice->workspace_id)->where('type', Item::TYPE_GIFT_CARD))
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'sales_document_id', 'item_id', 'name', 'quantity', 'unit_price']);
    }

    /** An issued invoice of the business, with its lines - one a credit note can be made from. */
    public function findIssuedInvoiceFor(Workspace $workspace, int $id): ?SalesDocument
    {
        return $workspace->salesDocuments()
            ->where('type', DocumentType::Invoice->value)
            ->where('status', SalesDocumentStatus::Issued->value)
            ->with(['lines', 'contact'])
            ->find($id);
    }

    /** Whether one of the business's $type documents already has $number. */
    public function numberTaken(Workspace $workspace, DocumentType $type, string $number): bool
    {
        return $workspace->salesDocuments()->where('type', $type->value)->where('number', $number)->exists();
    }

    /** Made through the business, so its workspace is never read from $data. */
    public function create(Workspace $workspace, array $data): SalesDocument
    {
        return $workspace->salesDocuments()->create($data);
    }

    /**
     * Made for the business by another app, $appId - Point of Sale's
     * invoice for a sale (Doc 18 Phase C2) - so its workspace is never read
     * from $data.
     */
    public function createMadeBy(Workspace $workspace, array $data, ?int $appId): SalesDocument
    {
        $document = $workspace->salesDocuments()->make($data);
        $document->source_app_id = $appId;
        $document->save();

        return $document;
    }

    /**
     * The subscriptions' billing periods its lines bill (Doc 20 Phase C1).
     *
     * @return list<int>
     */
    public function subscriptionPeriodIdsOf(SalesDocument $document): array
    {
        // Unordered: MySQL refuses DISTINCT ordered by a column it does not select.
        return $document->lines()->reorder()->whereNotNull('customer_subscription_period_id')->distinct()->pluck('customer_subscription_period_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Its lines' ids, by position. */
    public function lineIds(SalesDocument $document): array
    {
        return $document->lines()->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function update(SalesDocument $document, array $data): SalesDocument
    {
        $document->update($data);

        return $document;
    }

    /** Its lines become $rows, in their order - and it counts as changed, for anyone saving over it (Doc 14 section 22). */
    public function replaceLines(SalesDocument $document, array $rows): void
    {
        $document->lines()->delete();
        $document->lines()->createMany($rows);
        $document->unsetRelation('lines');
        $document->touch();
    }

    /**
     * Its lines become $rows, in their order. A row with the `id` of one of its
     * lines changes that line in place, so what links to it stays linked - a
     * sales order's lines and the invoices made from them (Doc 16 Phase B);
     * the other rows are added, and its lines left out deleted.
     */
    public function syncLines(SalesDocument $document, array $rows): void
    {
        $existing = $document->lines()->get()->keyBy('id');
        $kept     = [];

        foreach ($rows as $row) {
            $line = isset($row['id']) && ! in_array((int) $row['id'], $kept, true) ? $existing->get((int) $row['id']) : null;
            $data = Arr::except($row, 'id');

            $kept[] = $line ? tap($line)->update($data)->id : $document->lines()->create($data)->id;
        }

        $document->lines()->whereIn('id', $existing->keys()->diff($kept)->all())->delete();
        $document->unsetRelation('lines');
        $document->touch();
    }

    /** Whether any of $lineIds has something delivered, invoiced, returned or credited - or another document's line made from it. */
    public function linesInUse(array $lineIds): bool
    {
        return $lineIds !== [] && (
            SalesDocumentLine::query()->whereIn('id', $lineIds)->where(fn (Builder $query) => $query
                ->where('delivered_quantity', '>', 0)->orWhere('invoiced_quantity', '>', 0)
                ->orWhere('returned_quantity', '>', 0)->orWhere('credited_quantity', '>', 0))->exists()
            || SalesDocumentLine::query()->whereIn('source_line_id', $lineIds)->exists()
        );
    }

    /**
     * How much of each of $lineIds the $type documents made from them hold -
     * issued ones, or with $draft the drafts - by line id (Doc 16 Phase B2).
     *
     * @return array<int, string>
     */
    public function quantitiesFrom(array $lineIds, DocumentType $type, bool $draft = false): array
    {
        return $lineIds === [] ? [] : SalesDocumentLine::query()
            ->whereIn('source_line_id', $lineIds)
            ->whereHas('document', fn (Builder $query) => $query
                ->where('type', $type->value)
                ->where('status', ($draft ? SalesDocumentStatus::Draft : SalesDocumentStatus::Issued)->value))
            ->groupBy('source_line_id')
            ->selectRaw('source_line_id, sum(quantity) as total')
            ->pluck('total', 'source_line_id')
            ->map(fn ($total) => (string) $total)
            ->all();
    }

    /**
     * A sales order's invoices, deposits included, oldest first - void ones
     * only when asked (Doc 16 Phase D2): what it has billed.
     */
    public function invoicesOfOrder(SalesDocument $order, bool $withVoid = false): Collection
    {
        return SalesDocument::query()
            ->where('type', DocumentType::Invoice->value)
            ->where('source_id', $order->id)
            ->when(! $withVoid, fn (Builder $query) => $query->where('status', '!=', SalesDocumentStatus::Void->value))
            ->orderBy('id')
            ->get(['id', 'number', 'status', 'is_deposit', 'currency', 'price_tax_mode', 'grand_total', 'tax_total']);
    }

    /** A document's total as stored, however much of it was loaded. */
    public function grandTotalOf(SalesDocument $document): string
    {
        return (string) (SalesDocument::query()->whereKey($document->id)->value('grand_total') ?? '0');
    }

    /** A sales order's issued deposit invoices, oldest first, with their lines: what its later invoices deduct. */
    public function depositsOfOrder(SalesDocument $order): Collection
    {
        return SalesDocument::query()
            ->where('type', DocumentType::Invoice->value)
            ->where('source_id', $order->id)
            ->where('is_deposit', true)
            ->where('status', SalesDocumentStatus::Issued->value)
            ->with('lines')
            ->orderBy('document_date')
            ->orderBy('id')
            ->get();
    }

    /** What invoices not void deduct of a deposit invoice - $exceptId's lines aside. */
    public function deductedOf(SalesDocument $deposit, ?int $exceptId = null): string
    {
        $amounts = SalesDocumentLine::query()
            ->where('deposit_invoice_id', $deposit->id)
            ->when($exceptId, fn (Builder $query, int $id) => $query->where('sales_document_id', '!=', $id))
            ->whereHas('document', fn (Builder $query) => $query->where('status', '!=', SalesDocumentStatus::Void->value))
            ->pluck('amount');

        return Decimal::sum($amounts->map(fn ($amount) => bcsub('0', (string) $amount, 2)));
    }

    /**
     * What issued credit notes credited of each of a sales order's $lineIds,
     * through the issued invoice lines made from them, by order line id.
     *
     * @return array<int, string>
     */
    public function creditedFrom(array $lineIds): array
    {
        return $lineIds === [] ? [] : SalesDocumentLine::query()
            ->join('sales_document_lines as invoice_lines', 'invoice_lines.id', '=', 'sales_document_lines.source_line_id')
            ->join('sales_documents as notes', 'notes.id', '=', 'sales_document_lines.sales_document_id')
            ->join('sales_documents as invoices', 'invoices.id', '=', 'invoice_lines.sales_document_id')
            ->whereIn('invoice_lines.source_line_id', $lineIds)
            ->where('notes.type', DocumentType::CreditNote->value)
            ->where('notes.status', SalesDocumentStatus::Issued->value)
            ->where('invoices.status', SalesDocumentStatus::Issued->value)
            ->groupBy('invoice_lines.source_line_id')
            ->selectRaw('invoice_lines.source_line_id as order_line_id, sum(sales_document_lines.quantity) as total')
            ->pluck('total', 'order_line_id')
            ->map(fn ($total) => (string) $total)
            ->all();
    }

    /** Whether invoices made from $order are still drafts or issued - not voided. */
    public function hasOpenInvoicesFrom(SalesDocument $order): bool
    {
        return SalesDocument::query()
            ->where('source_id', $order->id)
            ->where('type', DocumentType::Invoice->value)
            ->whereIn('status', [SalesDocumentStatus::Draft->value, SalesDocumentStatus::Issued->value])
            ->exists();
    }

    /** Which of $lineIds belong to sales order $orderId - the only lines an invoice made from it may link to. */
    public function lineIdsOf(int $orderId, array $lineIds): array
    {
        return $lineIds === [] ? [] : SalesDocumentLine::query()->where('sales_document_id', $orderId)->whereIn('id', $lineIds)->pluck('id')->all();
    }

    public function updateLine(SalesDocumentLine $line, array $data): void
    {
        $line->update($data);
    }

    public function delete(SalesDocument $document): void
    {
        $document->delete();
    }

    /* ---------------------------------------------------------- revisions */

    /** The version before a change; an amended sales order's keeps why it was changed (Doc 16 Phase B). */
    public function addRevision(SalesDocument $document, int $revision, array $snapshot, ?int $userId, ?string $reason = null): SalesDocumentRevision
    {
        return $document->revisions()->create(['revision' => $revision, 'snapshot' => $snapshot, 'created_by' => $userId, 'reason' => $reason]);
    }

    public function revisionsOf(SalesDocument $document): Collection
    {
        return $document->revisions()->with('creator:id,first_name,last_name')->get(['id', 'sales_document_id', 'revision', 'reason', 'created_by', 'created_at']);
    }

    public function findRevision(SalesDocument $document, int $revision): ?SalesDocumentRevision
    {
        return $document->revisions()->where('revision', $revision)->first();
    }

    /* ---------------------------------------------------------- what is in use */

    public function usesContact(Contact $contact): bool
    {
        return SalesDocument::where('contact_id', $contact->id)->exists();
    }

    public function usesItem(Item $item): bool
    {
        return SalesDocumentLine::where('item_id', $item->id)->exists();
    }

    public function usesTaxRate(TaxRate $rate): bool
    {
        return SalesDocumentLine::where('tax_rate_id', $rate->id)->exists();
    }

    public function usesLocation(Location $location): bool
    {
        return SalesDocument::where('location_id', $location->id)->exists();
    }

    /** Whether the business has numbered any document - issued or sent: a transaction. */
    public function hasTransactions(Workspace $workspace): bool
    {
        return $workspace->salesDocuments()->whereNotNull('number')->exists();
    }

    /**
     * As the page counts statuses: draft and sent leave out what is past its
     * expiry date, and expired is exactly that.
     */
    private function whereStatus(Builder $query, DocumentType $type, string $status, string $today): Builder
    {
        $open = [SalesDocumentStatus::Draft->value, SalesDocumentStatus::Sent->value];

        if ($type->isOffer() && $status === SalesDocumentStatus::EXPIRED) {
            return $query->whereIn('status', $open)->where('expiry_date', '<', $today);
        }

        if ($type->isOffer() && in_array($status, $open, true)) {
            return $query->where('status', $status)->where(fn (Builder $query) => $query->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today));
        }

        return $query->where('status', $status);
    }
}
