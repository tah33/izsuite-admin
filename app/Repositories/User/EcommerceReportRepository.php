<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\SalesDocumentLine;
use App\Models\User\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What eCommerce's reports read (Doc 19 section 19.41 - Phase J3): its
 * orders' issued invoices and their lines - each dated as its invoice - and
 * the issued credit notes of those invoices and theirs - each dated as its
 * credit note - between two business days; and the orders placed between two
 * moments. Each with its order's storefront, location, addresses and
 * campaign, at the user's locations, narrowed to a location or storefront;
 * amounts come in the base currency, or with what turns them into it.
 */
class EcommerceReportRepository
{
    /** What a sale or a refund says of its order. */
    private const ORDER = [
        'ecommerce_orders.id as order_id', 'ecommerce_orders.number as order_number', 'ecommerce_orders.storefront_id', 'storefronts.name as storefront_name',
        'ecommerce_orders.location_id', 'locations.name as location_name', 'ecommerce_orders.shipping_address', 'ecommerce_orders.billing_address', 'ecommerce_orders.campaign',
    ];

    /** The orders whose invoice is issued and dated $from to $to: each with its invoice's contact and base totals. */
    public function sales(Workspace $workspace, string $from, string $to, array $filters): Collection
    {
        return $this->documents($workspace, $filters, 'ecommerce_orders.sales_document_id', 'id', DocumentType::Invoice, $from, $to)
            ->orderBy('ecommerce_orders.id')
            ->get($this->documentColumns());
    }

    /** The issued credit notes of those orders' invoices dated $from to $to - an online refund's, or one made in Sales - each with its contact and base totals. */
    public function refunds(Workspace $workspace, string $from, string $to, array $filters): Collection
    {
        return $this->documents($workspace, $filters, 'ecommerce_orders.sales_document_id', 'source_id', DocumentType::CreditNote, $from, $to)
            ->orderBy('documents.id')
            ->get($this->documentColumns());
    }

    /** The item lines of sales()' invoices - what SalesFigures::lineNet() needs of each - with their item's category and brand. */
    public function saleLines(Workspace $workspace, string $from, string $to, array $filters): Collection
    {
        return $this->lines($workspace, $filters, 'sales_documents.id', DocumentType::Invoice, $from, $to);
    }

    /** The item lines of refunds()' credit notes, as saleLines() gives an invoice's. */
    public function refundLines(Workspace $workspace, string $from, string $to, array $filters): Collection
    {
        return $this->lines($workspace, $filters, 'sales_documents.source_id', DocumentType::CreditNote, $from, $to);
    }

    /** The orders placed between $from and $to - each where it stands now, and its total in the base currency at its own rate. */
    public function placed(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        return $this->narrowed(DB::table('ecommerce_orders'), $workspace, $filters)
            ->whereBetween('ecommerce_orders.placed_at', [$from, $to])
            ->orderBy('ecommerce_orders.id')
            ->get(['ecommerce_orders.id', 'ecommerce_orders.status', 'ecommerce_orders.payment_status', 'ecommerce_orders.fulfilment_status', 'ecommerce_orders.base_grand_total']);
    }

    /** The orders with their $type documents - the order's own invoice ($own id), or those whose $own source it is - issued and dated $from to $to. */
    private function documents(Workspace $workspace, array $filters, string $invoice, string $own, DocumentType $type, string $from, string $to): Builder
    {
        return $this->narrowed(DB::table('ecommerce_orders'), $workspace, $filters)
            ->join('sales_documents as documents', "documents.{$own}", '=', $invoice)
            ->leftJoin('storefronts', 'storefronts.id', '=', 'ecommerce_orders.storefront_id')
            ->leftJoin('locations', 'locations.id', '=', 'ecommerce_orders.location_id')
            ->leftJoin('contacts', 'contacts.id', '=', 'documents.contact_id')
            ->where('documents.type', $type->value)
            ->where('documents.status', SalesDocumentStatus::Issued->value)
            ->whereBetween('documents.document_date', [$from, $to]);
    }

    private function documentColumns(): array
    {
        return [
            ...self::ORDER,
            'documents.id', 'documents.number', 'documents.document_date', 'documents.contact_id', 'contacts.name as contact_name',
            'documents.base_net_total', 'documents.base_tax_total', 'documents.base_grand_total',
        ];
    }

    /** The item lines of $type documents - an order's invoice by $column, its credit notes by theirs - issued and dated $from to $to. */
    private function lines(Workspace $workspace, array $filters, string $column, DocumentType $type, string $from, string $to): Collection
    {
        return $this->narrowed(SalesDocumentLine::query(), $workspace, $filters)
            ->join('sales_documents', 'sales_documents.id', '=', 'sales_document_lines.sales_document_id')
            ->join('ecommerce_orders', 'ecommerce_orders.sales_document_id', '=', $column)
            ->leftJoin('items', 'items.id', '=', 'sales_document_lines.item_id')
            ->leftJoin('item_categories', 'item_categories.id', '=', 'items.category_id')
            ->leftJoin('item_brands', 'item_brands.id', '=', 'items.brand_id')
            ->whereNotNull('sales_document_lines.item_id')
            ->where('sales_documents.type', $type->value)
            ->where('sales_documents.status', SalesDocumentStatus::Issued->value)
            ->whereBetween('sales_documents.document_date', [$from, $to])
            ->orderBy('sales_document_lines.id')
            ->get([
                'sales_document_lines.id as line_id', 'sales_document_lines.item_id', 'sales_document_lines.name', 'sales_document_lines.quantity', 'sales_document_lines.amount',
                'sales_document_lines.tax_amount', 'sales_document_lines.sales_document_id',
                'sales_documents.subtotal', 'sales_documents.discount_total', 'sales_documents.price_tax_mode', 'sales_documents.exchange_rate',
                'items.category_id', 'item_categories.name as category_name', 'items.brand_id', 'item_brands.name as brand_name',
            ]);
    }

    /** $query of online orders narrowed to the business, the user's locations, and a location or storefront asked for. */
    private function narrowed(Builder|EloquentBuilder $query, Workspace $workspace, array $filters): Builder|EloquentBuilder
    {
        return $query
            ->where('ecommerce_orders.workspace_id', $workspace->id)
            ->when(isset($filters['location_ids']), fn ($query) => $query->whereIn('ecommerce_orders.location_id', $filters['location_ids']))
            ->when($filters['location_id'] ?? null, fn ($query, $id) => $query->where('ecommerce_orders.location_id', $id))
            ->when($filters['storefront_id'] ?? null, fn ($query, $id) => $query->where('ecommerce_orders.storefront_id', $id));
    }
}
