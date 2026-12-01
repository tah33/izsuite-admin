<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderLine;
use App\Models\User\Item;
use App\Models\User\SalesDocumentLine;
use App\Models\User\SalesPayment;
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
 * moments, and (Phase J4a) the times their payments were marked failed -
 * and (J4b) their deliveries, shipments and pickups, and discounts; and
 * (J5a) the carts abandoned and started, the returns asked for and the
 * refunds made between two moments - and (J5b) the orders' digital
 * products and services, and the product reviews written. Each
 * with its order's storefront, location, addresses and campaign, at the
 * user's locations, narrowed to a location or storefront; amounts come in the
 * base currency, or with what turns them into it.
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

    /**
     * The orders placed between $from and $to - each where it stands now, its
     * total in the base currency at its own rate, the payment method it was
     * placed with as it was then, how often its payment was marked failed,
     * and (Phase J4a) what its completed payments brought in, in the base
     * currency.
     */
    public function placed(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        $received = DB::table('sales_payments')
            ->where('kind', SalesPayment::PAYMENT)
            ->where('status', SalesPayment::COMPLETED)
            ->groupBy('sales_document_id')
            ->selectRaw('sales_document_id, sum(base_amount) as received');

        return $this->narrowed(DB::table('ecommerce_orders'), $workspace, $filters)
            ->leftJoinSub($received, 'received', 'received.sales_document_id', '=', 'ecommerce_orders.sales_document_id')
            ->whereBetween('ecommerce_orders.placed_at', [$from, $to])
            ->orderBy('ecommerce_orders.id')
            ->get([
                'ecommerce_orders.id', 'ecommerce_orders.status', 'ecommerce_orders.payment_status', 'ecommerce_orders.fulfilment_status', 'ecommerce_orders.base_grand_total',
                'ecommerce_orders.ecommerce_payment_method_id', 'ecommerce_orders.payment_snapshot', 'ecommerce_orders.payment_failures', 'received.received',
            ]);
    }

    /**
     * Each time an order's payment was marked failed between $from and $to
     * (Phase J4a) - its method as it was then, what the order owed, why, who
     * marked it - with its order's number and customer, and where its
     * payment stands now.
     */
    public function failures(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        return $this->narrowed(DB::table('ecommerce_payment_failures as failures'), $workspace, $filters)
            ->join('ecommerce_orders', 'ecommerce_orders.id', '=', 'failures.ecommerce_order_id')
            ->leftJoin('users as markers', 'markers.id', '=', 'failures.created_by')
            ->whereBetween('failures.created_at', [$from, $to])
            ->orderBy('failures.created_at')
            ->orderBy('failures.id')
            ->get([
                'failures.id', 'failures.created_at', 'failures.method_name', 'failures.reported', 'failures.owed', 'failures.currency', 'failures.reason',
                'ecommerce_orders.id as order_id', 'ecommerce_orders.number as order_number', 'ecommerce_orders.customer', 'ecommerce_orders.payment_status',
                'markers.first_name as marker_first_name', 'markers.last_name as marker_last_name',
            ]);
    }

    /**
     * The orders placed between $from and $to that are delivered - shipped or
     * collected - and not cancelled (Phase J4b): each with its delivery as it
     * was placed, what its delivery was charged, where its delivery stands
     * now, and the last day it was delivered or collected.
     */
    public function deliveries(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        $completed = DB::table('ecommerce_fulfilments')->where('status', '!=', 'cancelled')->groupBy('ecommerce_order_id')
            ->selectRaw('ecommerce_order_id, max(completed_on) as completed_on');

        return $this->narrowed(DB::table('ecommerce_orders'), $workspace, $filters)
            ->leftJoinSub($completed, 'completed', 'completed.ecommerce_order_id', '=', 'ecommerce_orders.id')
            ->whereBetween('ecommerce_orders.placed_at', [$from, $to])
            ->where('ecommerce_orders.status', '!=', EcommerceOrder::CANCELLED)
            ->whereIn('ecommerce_orders.delivery', [EcommerceOrder::SHIPPING, EcommerceOrder::PICKUP])
            ->orderBy('ecommerce_orders.id')
            ->get([
                'ecommerce_orders.id', 'ecommerce_orders.delivery', 'ecommerce_orders.delivery_snapshot', 'ecommerce_orders.shipping_total', 'ecommerce_orders.exchange_rate',
                'ecommerce_orders.fulfilment_status', 'ecommerce_orders.placed_at', 'completed.completed_on',
            ]);
    }

    /**
     * The shipments and pickups sent or made ready from $fromDate to
     * $toDate, cancelled ones aside (Phase J4b): each with where it went
     * from, its carrier, when it was delivered or collected, and its order's
     * placing and delivery as it was placed.
     */
    public function fulfilments(Workspace $workspace, string $fromDate, string $toDate, array $filters): Collection
    {
        return $this->narrowed(DB::table('ecommerce_fulfilments as fulfilments'), $workspace, $filters)
            ->join('ecommerce_orders', 'ecommerce_orders.id', '=', 'fulfilments.ecommerce_order_id')
            ->leftJoin('locations', 'locations.id', '=', 'fulfilments.location_id')
            ->where('fulfilments.status', '!=', 'cancelled')
            ->whereBetween('fulfilments.fulfilled_on', [$fromDate, $toDate])
            ->orderBy('fulfilments.fulfilled_on')
            ->orderBy('fulfilments.id')
            ->get([
                'fulfilments.id', 'fulfilments.kind', 'fulfilments.fulfilled_on', 'fulfilments.completed_on', 'fulfilments.carrier', 'fulfilments.location_id', 'locations.name as location_name',
                'ecommerce_orders.placed_at', 'ecommerce_orders.delivery', 'ecommerce_orders.delivery_snapshot',
            ]);
    }

    /**
     * The discounts - codes and automatic ones - taken by the orders placed
     * between $from and $to, cancelled ones aside (Phase J4b): each as it was
     * then, with what it took off in its order's currency, and its order's
     * total in the base currency and rate.
     */
    public function promotions(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        return $this->narrowed(DB::table('ecommerce_order_promotions as promotions'), $workspace, $filters)
            ->join('ecommerce_orders', 'ecommerce_orders.id', '=', 'promotions.ecommerce_order_id')
            ->whereBetween('ecommerce_orders.placed_at', [$from, $to])
            ->where('ecommerce_orders.status', '!=', EcommerceOrder::CANCELLED)
            ->orderBy('promotions.id')
            ->get([
                'promotions.ecommerce_discount_id', 'promotions.name', 'promotions.code', 'promotions.kind', 'promotions.off',
                'ecommerce_orders.id as order_id', 'ecommerce_orders.exchange_rate', 'ecommerce_orders.base_grand_total',
            ]);
    }

    /**
     * The carts last abandoned between $from and $to (Phase J5a) - each with
     * its customer as checkout learnt them, storefront, how many products it
     * held, what it came to as last priced, its recovery e-mail, where it
     * stands now and, once placed, its order.
     */
    public function abandonedCarts(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        $items = DB::table('ecommerce_cart_lines')->groupBy('ecommerce_cart_id')->selectRaw('ecommerce_cart_id, sum(quantity) as items');

        return $this->cartsAt($workspace, $filters)
            ->leftJoinSub($items, 'items', 'items.ecommerce_cart_id', '=', 'ecommerce_carts.id')
            ->leftJoin('ecommerce_orders', 'ecommerce_orders.ecommerce_cart_id', '=', 'ecommerce_carts.id')
            ->whereBetween('ecommerce_carts.abandoned_at', [$from, $to])
            ->orderBy('ecommerce_carts.abandoned_at')
            ->orderBy('ecommerce_carts.id')
            ->get([
                'ecommerce_carts.id', 'ecommerce_carts.abandoned_at', 'ecommerce_carts.customer_name', 'ecommerce_carts.customer_email', 'ecommerce_carts.marketing', 'ecommerce_carts.status',
                'ecommerce_carts.currency', 'ecommerce_carts.grand_total', 'ecommerce_carts.recovery_sent_at', 'ecommerce_carts.converted_at', 'storefronts.name as storefront_name', 'items.items',
                'ecommerce_orders.id as order_id', 'ecommerce_orders.number as order_number',
            ]);
    }

    /** The carts started between $from and $to (Phase J5a), each where it stands now: reached checkout, abandoned, placed - after its recovery e-mail or not. */
    public function cartsStarted(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        return $this->cartsAt($workspace, $filters)
            ->whereBetween('ecommerce_carts.created_at', [$from, $to])
            ->orderBy('ecommerce_carts.id')
            ->get([
                'ecommerce_carts.id', 'ecommerce_carts.created_at', 'ecommerce_carts.storefront_id', 'storefronts.name as storefront_name', 'ecommerce_carts.customer_email',
                'ecommerce_carts.storefront_customer_id', 'ecommerce_carts.status', 'ecommerce_carts.abandoned_at', 'ecommerce_carts.recovery_sent_at', 'ecommerce_carts.converted_at',
            ]);
    }

    /** The returns asked for between $from and $to (Phase J5a): each where it stands now, why, what the customer would like, its storefront and how many it asked back. */
    public function returnsAsked(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        $items = DB::table('ecommerce_return_lines')->groupBy('ecommerce_return_id')->selectRaw('ecommerce_return_id, sum(quantity) as items');

        return $this->narrowed(DB::table('ecommerce_returns'), $workspace, $filters)
            ->join('ecommerce_orders', 'ecommerce_orders.id', '=', 'ecommerce_returns.ecommerce_order_id')
            ->leftJoin('storefronts', 'storefronts.id', '=', 'ecommerce_orders.storefront_id')
            ->leftJoinSub($items, 'items', 'items.ecommerce_return_id', '=', 'ecommerce_returns.id')
            ->whereBetween('ecommerce_returns.created_at', [$from, $to])
            ->orderBy('ecommerce_returns.id')
            ->get([
                'ecommerce_returns.id', 'ecommerce_returns.created_at', 'ecommerce_returns.status', 'ecommerce_returns.reason', 'ecommerce_returns.resolution',
                'ecommerce_orders.storefront_id', 'storefronts.name as storefront_name', 'items.items',
            ]);
    }

    /** The refunds made between $from and $to (Phase J5a): what each credited, paid back and kept, its order's rate and storefront, and its return's why and resolution, if it refunded one. */
    public function refundsMade(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        return $this->narrowed(DB::table('ecommerce_refunds'), $workspace, $filters)
            ->join('ecommerce_orders', 'ecommerce_orders.id', '=', 'ecommerce_refunds.ecommerce_order_id')
            ->leftJoin('storefronts', 'storefronts.id', '=', 'ecommerce_orders.storefront_id')
            ->leftJoin('ecommerce_returns', 'ecommerce_returns.id', '=', 'ecommerce_refunds.ecommerce_return_id')
            ->whereBetween('ecommerce_refunds.created_at', [$from, $to])
            ->orderBy('ecommerce_refunds.id')
            ->get([
                'ecommerce_refunds.id', 'ecommerce_refunds.created_at', 'ecommerce_refunds.total', 'ecommerce_refunds.refunded', 'ecommerce_refunds.kept', 'ecommerce_orders.exchange_rate',
                'ecommerce_orders.storefront_id', 'storefronts.name as storefront_name', 'ecommerce_returns.reason', 'ecommerce_returns.resolution',
            ]);
    }

    /**
     * The digital products and services on the orders placed between $from
     * and $to, cancelled orders aside (Phase J5b) - each line whose item is
     * digital or a service - with its item's way of delivering it, and its
     * delivery once one was made (Phase G3a: made as it is delivered): how,
     * where it stands, when it was delivered or performed, and how often it
     * was downloaded; and its order's placing.
     */
    public function digitalDeliveries(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        $downloads = DB::table('ecommerce_order_downloads')->groupBy('ecommerce_order_delivery_id')->selectRaw('ecommerce_order_delivery_id, count(*) as downloads');

        return $this->narrowed(DB::table('ecommerce_order_lines as lines'), $workspace, $filters)
            ->join('ecommerce_orders', 'ecommerce_orders.id', '=', 'lines.ecommerce_order_id')
            ->join('items', 'items.id', '=', 'lines.item_id')
            ->leftJoin('ecommerce_order_deliveries as deliveries', 'deliveries.ecommerce_order_line_id', '=', 'lines.id')
            ->leftJoinSub($downloads, 'downloads', 'downloads.ecommerce_order_delivery_id', '=', 'deliveries.id')
            ->where('lines.kind', EcommerceOrderLine::PRODUCT)
            ->whereIn('items.type', [Item::TYPE_DIGITAL, Item::TYPE_SERVICE])
            ->whereBetween('ecommerce_orders.placed_at', [$from, $to])
            ->where('ecommerce_orders.status', '!=', EcommerceOrder::CANCELLED)
            ->orderBy('lines.id')
            ->get([
                'lines.id', 'lines.item_id', 'lines.title', 'items.type as item_type', 'items.delivery_method as item_method',
                'deliveries.kind', 'deliveries.method', 'deliveries.status', 'deliveries.delivered_at', 'deliveries.performed_on', 'ecommerce_orders.placed_at', 'downloads.downloads',
            ]);
    }

    /**
     * The product reviews written between $from and $to (Phase J5b), at the
     * storefronts of the user's locations and those asked for: each one's
     * product as the catalog lists it, rating and where it stands now.
     */
    public function reviews(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        return DB::table('ecommerce_reviews')
            ->join('catalog_products', 'catalog_products.id', '=', 'ecommerce_reviews.catalog_product_id')
            ->leftJoin('storefronts', 'storefronts.id', '=', 'ecommerce_reviews.storefront_id')
            ->where('ecommerce_reviews.workspace_id', $workspace->id)
            ->when(isset($filters['location_ids']), fn ($query) => $query->whereIn('storefronts.location_id', $filters['location_ids']))
            ->when($filters['location_id'] ?? null, fn ($query, $id) => $query->where('storefronts.location_id', $id))
            ->when($filters['storefront_id'] ?? null, fn ($query, $id) => $query->where('ecommerce_reviews.storefront_id', $id))
            ->whereBetween('ecommerce_reviews.created_at', [$from, $to])
            ->orderBy('ecommerce_reviews.id')
            ->get(['ecommerce_reviews.id', 'ecommerce_reviews.catalog_product_id', 'catalog_products.title', 'ecommerce_reviews.rating', 'ecommerce_reviews.status']);
    }

    /** The business's carts, at the user's locations and the location asked for - each by its storefront's - and the storefront asked for, with its storefront (Phase J5a). */
    private function cartsAt(Workspace $workspace, array $filters): Builder
    {
        return DB::table('ecommerce_carts')
            ->join('storefronts', 'storefronts.id', '=', 'ecommerce_carts.storefront_id')
            ->where('ecommerce_carts.workspace_id', $workspace->id)
            ->when(isset($filters['location_ids']), fn ($query) => $query->whereIn('storefronts.location_id', $filters['location_ids']))
            ->when($filters['location_id'] ?? null, fn ($query, $id) => $query->where('storefronts.location_id', $id))
            ->when($filters['storefront_id'] ?? null, fn ($query, $id) => $query->where('ecommerce_carts.storefront_id', $id));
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
                // Phase J5b: the item's purchase price now, for the estimated margin.
                'items.purchase_price',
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
