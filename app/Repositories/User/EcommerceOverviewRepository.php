<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\EcommerceCart;
use App\Models\User\EcommerceOrder;
use App\Support\Decimal;
use App\Models\User\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What eCommerce did in a period (Doc 19 sections 19.3 and 19.40 - Phase
 * J1), for its Overview and the Dashboard: at $locationIds - any, for null -
 * by each order's location (a cart's by its storefront's), each amount in the
 * base currency at its own rate. Its sales are its orders' issued invoices
 * alone (19.40); orders waiting for payment or delivery are as they stand now.
 */
class EcommerceOverviewRepository
{
    /** The payment statuses of an order still to be paid. */
    public const UNPAID = [EcommerceOrder::UNPAID, EcommerceOrder::PAYMENT_PENDING, EcommerceOrder::PARTIALLY_PAID, EcommerceOrder::PAYMENT_FAILED];

    /** The delivery statuses of a confirmed order still to reach its customer. */
    public const UNSENT = [EcommerceOrder::UNFULFILLED, EcommerceOrder::PARTIALLY_FULFILLED, EcommerceOrder::READY_FOR_PICKUP];

    /** @return array{count: int, cancelled: int} the orders placed between $from and $to - those cancelled apart */
    public function orders(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, ?array $locationIds): array
    {
        $row = $this->at($workspace, $locationIds)
            ->whereBetween('ecommerce_orders.placed_at', [$from, $to])
            ->selectRaw('coalesce(sum(case when ecommerce_orders.status = ? then 0 else 1 end), 0) as placed, coalesce(sum(case when ecommerce_orders.status = ? then 1 else 0 end), 0) as cancelled', [EcommerceOrder::CANCELLED, EcommerceOrder::CANCELLED])
            ->first();

        return ['count' => (int) ($row->placed ?? 0), 'cancelled' => (int) ($row->cancelled ?? 0)];
    }

    /** @return array{count: int, total: string} the orders' invoices issued from $fromDate to $toDate (the business's days), and their total */
    public function sales(Workspace $workspace, string $fromDate, string $toDate, ?array $locationIds): array
    {
        $row = $this->invoiced($workspace, $fromDate, $toDate, $locationIds)
            ->selectRaw('count(*) as invoices, coalesce(sum(sales_documents.base_grand_total), 0) as total')
            ->first();

        return ['count' => (int) ($row->invoices ?? 0), 'total' => Decimal::round((string) ($row->total ?? '0'))];
    }

    /**
     * The orders still to be paid now - cancelled ones aside - how many, and
     * the $limit placed first, each with its customer, total and payment status.
     *
     * @return array{count: int, orders: Collection}
     */
    public function awaitingPayment(Workspace $workspace, ?array $locationIds, int $limit): array
    {
        return $this->waiting($this->at($workspace, $locationIds)->where('ecommerce_orders.status', '!=', EcommerceOrder::CANCELLED)->whereIn('ecommerce_orders.payment_status', self::UNPAID), $limit);
    }

    /**
     * The confirmed orders still to be sent or collected now - held and
     * cancelled ones aside - how many, and the $limit placed first.
     *
     * @return array{count: int, orders: Collection}
     */
    public function awaitingFulfilment(Workspace $workspace, ?array $locationIds, int $limit): array
    {
        return $this->waiting($this->at($workspace, $locationIds)->whereIn('ecommerce_orders.status', [EcommerceOrder::CONFIRMED, EcommerceOrder::PROCESSING])->whereIn('ecommerce_orders.fulfilment_status', self::UNSENT), $limit);
    }

    /** @return array{abandoned: int, recovered: int} the carts abandoned between $from and $to and still so, and those placed then after a recovery e-mail */
    public function carts(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, ?array $locationIds): array
    {
        $carts = fn () => DB::table('ecommerce_carts')->where('ecommerce_carts.workspace_id', $workspace->id)
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('ecommerce_carts.storefront_id', DB::table('storefronts')->select('id')->where('workspace_id', $workspace->id)->whereIn('location_id', $locationIds)));

        return [
            'abandoned' => $carts()->where('status', EcommerceCart::ABANDONED)->whereBetween('abandoned_at', [$from, $to])->count(),
            'recovered' => $carts()->where('status', EcommerceCart::CONVERTED)->whereNotNull('recovery_sent_at')->whereBetween('converted_at', [$from, $to])->count(),
        ];
    }

    /** @return array{returns: int, refunds: int, credited: string, refunded: string} the returns asked for between $from and $to, and the refunds made: what their credit notes credit, and what was paid back */
    public function returns(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, ?array $locationIds): array
    {
        $returns = $this->at($workspace, $locationIds)
            ->join('ecommerce_returns', 'ecommerce_returns.ecommerce_order_id', '=', 'ecommerce_orders.id')
            ->whereBetween('ecommerce_returns.created_at', [$from, $to])
            ->count();
        $refunds = $this->at($workspace, $locationIds)
            ->join('ecommerce_refunds', 'ecommerce_refunds.ecommerce_order_id', '=', 'ecommerce_orders.id')
            ->leftJoin('sales_documents', 'sales_documents.id', '=', 'ecommerce_refunds.credit_note_id')
            ->whereBetween('ecommerce_refunds.created_at', [$from, $to])
            ->selectRaw('count(*) as refunds, coalesce(sum(sales_documents.base_grand_total), 0) as credited, coalesce(sum(ecommerce_refunds.refunded * ecommerce_orders.exchange_rate), 0) as refunded')
            ->first();

        return [
            'returns'  => $returns,
            'refunds'  => (int) ($refunds->refunds ?? 0),
            'credited' => Decimal::round((string) ($refunds->credited ?? '0')),
            'refunded' => Decimal::round((string) ($refunds->refunded ?? '0')),
        ];
    }

    /** @return Collection<int, object> the products the orders' invoices issued from $fromDate to $toDate sold most - by what they took before tax - each its name, quantity and amount, at most $limit */
    public function topProducts(Workspace $workspace, string $fromDate, string $toDate, ?array $locationIds, int $limit): Collection
    {
        return $this->invoiced($workspace, $fromDate, $toDate, $locationIds)
            ->join('sales_document_lines', 'sales_document_lines.sales_document_id', '=', 'sales_documents.id')
            ->whereNotNull('sales_document_lines.item_id')
            ->groupBy('sales_document_lines.item_id', 'sales_document_lines.name')
            ->selectRaw('sales_document_lines.name as name, sum(sales_document_lines.quantity) as quantity, sum(sales_document_lines.amount * ecommerce_orders.exchange_rate) as amount')
            ->orderByDesc('amount')
            ->orderBy('sales_document_lines.name')
            ->limit($limit)
            ->get();
    }

    /** $orders' count, and the $limit of them placed first, each with what a row shows. */
    private function waiting(Builder $orders, int $limit): array
    {
        return [
            'count'  => (clone $orders)->count(),
            'orders' => $limit > 0
                ? $orders->orderBy('ecommerce_orders.placed_at')->orderBy('ecommerce_orders.id')->limit($limit)
                    ->get(['ecommerce_orders.id', 'ecommerce_orders.number', 'ecommerce_orders.customer', 'ecommerce_orders.currency', 'ecommerce_orders.grand_total', 'ecommerce_orders.payment_status', 'ecommerce_orders.fulfilment_status', 'ecommerce_orders.placed_at'])
                : collect(),
        ];
    }

    /** The orders' invoices issued from $fromDate to $toDate, with their orders. */
    private function invoiced(Workspace $workspace, string $fromDate, string $toDate, ?array $locationIds): Builder
    {
        return $this->at($workspace, $locationIds)
            ->join('sales_documents', 'sales_documents.id', '=', 'ecommerce_orders.sales_document_id')
            ->where('sales_documents.type', DocumentType::Invoice->value)
            ->where('sales_documents.status', SalesDocumentStatus::Issued->value)
            ->whereBetween('sales_documents.document_date', [$fromDate, $toDate]);
    }

    /** The business's online orders at $locationIds (any, for null). */
    private function at(Workspace $workspace, ?array $locationIds): Builder
    {
        return DB::table('ecommerce_orders')->where('ecommerce_orders.workspace_id', $workspace->id)
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('ecommerce_orders.location_id', $locationIds));
    }
}
