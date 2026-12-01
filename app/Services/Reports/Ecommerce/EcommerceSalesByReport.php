<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * eCommerce Sales Summary and eCommerce's "Sales by" reports (Doc 19 section
 * 19.41 - Phase J3): its orders' invoices before tax, with their tax, in the
 * base currency, less what their credit notes credit - grouped by day, week
 * or month (every one of the range), storefront, location, the country the
 * order went to, customer, the source or campaign its visit came from - or,
 * line by line, by product, category or brand. Periods in their order, any
 * other group biggest first. Each "Sales by" report is this one grouped one
 * way (ReportCatalog::GROUPED); Sales by Source or Campaign by either.
 */
class EcommerceSalesByReport extends EcommerceReport
{
    /** Each grouping's column heading. */
    public const GROUPS = [
        'day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'storefront' => 'Storefront', 'location' => 'Location', 'country' => 'Country or Region',
        'customer' => 'Customer', 'source' => 'Source', 'campaign' => 'Campaign', 'product' => 'Product', 'category' => 'Category', 'brand' => 'Brand',
    ];

    /** Sales by Source or Campaign groups by one of the two. */
    public const VISITS = ['source', 'campaign'];

    private const BY_LINE = ['product', 'category', 'brand'];

    private const BLANK = ['orders' => 0, 'net_sales' => '0.00', 'tax' => '0.00', 'total' => '0.00', 'refunds' => '0.00', 'refunds_tax' => '0.00'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by   = $this->grouping($filters);
        $base = $workspace->base_currency;

        if (in_array($by, self::BY_LINE, true)) {
            return $this->byLine($workspace, $filters, $by, $base);
        }

        $rows = $this->periodRows($filters, $by, self::BLANK);

        foreach ($this->ecommerce->sales($workspace, $filters['from'], $filters['to'], $filters) as $sale) {
            [$key, $label, $order, $link] = $this->groupOf($filters, $by, $sale);
            $rows[$key] ??= ['group' => $label, 'order' => $order, ...self::BLANK, 'link' => $link];
            $rows[$key]['orders']++;
            $rows[$key]['net_sales'] = $this->add($rows[$key]['net_sales'], (string) $sale->base_net_total);
            $rows[$key]['tax']       = $this->add($rows[$key]['tax'], (string) $sale->base_tax_total);
            $rows[$key]['total']     = $this->add($rows[$key]['total'], (string) $sale->base_grand_total);
        }

        foreach ($this->ecommerce->refunds($workspace, $filters['from'], $filters['to'], $filters) as $refund) {
            [$key, $label, $order, $link] = $this->groupOf($filters, $by, $refund);
            $rows[$key] ??= ['group' => $label, 'order' => $order, ...self::BLANK, 'link' => $link];
            $rows[$key]['refunds']     = $this->add($rows[$key]['refunds'], (string) $refund->base_net_total);
            $rows[$key]['refunds_tax'] = $this->add($rows[$key]['refunds_tax'], (string) $refund->base_tax_total);
        }

        $rows    = $this->sorted(array_map(fn (array $row) => $this->finished($row), $rows), $by, 'net');
        $totals  = $this->totals($rows, ['net_sales', 'tax', 'total', 'refunds', 'net', 'net_tax']);
        $orders  = array_sum(array_column($rows, 'orders'));
        $taxed   = $this->taxesShown($workspace);
        $columns = array_values(array_filter([
            $this->column('group', self::GROUPS[$by]),
            $this->column('orders', 'Orders', 'number'),
            $this->column('net_sales', 'Sales Before Tax', 'money', $base),
            $taxed ? $this->column('tax', 'Tax', 'money', $base) : null,
            $this->column('total', 'Total', 'money', $base),
            $this->column('average', 'Average Order', 'money', $base),
            $this->column('refunds', 'Refunds', 'money', $base),
            $this->column('net', 'Net Sales', 'money', $base),
            $taxed ? $this->column('net_tax', 'Net Tax', 'money', $base) : null,
        ]));

        return new ReportTable(
            title: $filters['report_name'] ?? 'eCommerce Sales Summary',
            period: $this->scope($filters),
            columns: $columns,
            // Each row as its columns show it - ReportTableResource keeps no more of it - and the totals likewise.
            rows: $rows,
            totals: $this->shown(['group' => 'Total', 'orders' => $orders, ...$totals, 'average' => $this->averaged($totals['total'], $orders)], $columns),
            summary: ($filters['report_key'] ?? null) === 'ecommerce-sales-summary' ? [
                ['label' => 'Sales Before Tax', 'value' => $totals['net_sales'], 'currency' => $base],
                ['label' => 'Refunds', 'value' => $totals['refunds'], 'currency' => $base],
                ['label' => 'Net Sales', 'value' => $totals['net'], 'currency' => $base],
                ['label' => 'Average Order', 'value' => $this->averaged($totals['total'], $orders) ?? '0.00', 'currency' => $base],
            ] : [],
            notes: array_values(array_filter([
                self::ONCE.' Net Sales is before tax: sales less refunds. Sales include delivery charges.',
                $by === 'country' ? "An order's country is where it was sent - one collected, or with nothing to send, its billing address's." : null,
                $by === 'source' ? "An order's source is the utm_source its visit arrived with - else the site that sent it." : null,
                $by === 'campaign' ? "An order's campaign is the utm_campaign its visit arrived with." : null,
                $by === 'customer' ? 'A refund counts for the customer its credit note is for.' : null,
            ])),
            chart: in_array($by, self::PERIODS, true) ? ['label' => 'group', 'value' => 'net'] : null,
        );
    }

    /** How it groups: as told - Sales by Source or Campaign by source unless told campaign - else by day, as the summary is unless told. */
    private function grouping(array $filters): string
    {
        $by = $filters['group_by'] ?? '';

        if (($filters['report_key'] ?? null) === 'ecommerce-sales-by-source') {
            return in_array($by, self::VISITS, true) ? $by : 'source';
        }

        return array_key_exists($by, self::GROUPS) ? $by : 'day';
    }

    /** A row's net sales and tax - less its refunds' - and its average order. */
    private function finished(array $row): array
    {
        return [
            ...$row,
            'average' => $this->averaged($row['total'], $row['orders']),
            'net'     => $this->subtract($row['net_sales'], $row['refunds']),
            'net_tax' => $this->subtract($row['tax'], $row['refunds_tax']),
        ];
    }

    /** Product, category or brand: each invoice's product lines, less its credit notes' - by quantity and before tax. */
    private function byLine(Workspace $workspace, array $filters, string $by, string $base): ReportTable
    {
        $rows = array_values($this->lineRows($workspace, $filters, $by));
        usort($rows, fn (array $a, array $b) => bccomp($b['net'], $a['net'], 2) ?: strcmp($a['group'], $b['group']));

        return new ReportTable(
            title: $filters['report_name'] ?? 'eCommerce Sales Summary',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('quantity', 'Quantity Sold', 'number'),
                $this->column('net_sales', 'Sales Before Tax', 'money', $base),
                $this->column('refunded_quantity', 'Quantity Refunded', 'number'),
                $this->column('refunds', 'Refunds', 'money', $base),
                $this->column('net', 'Net Sales', 'money', $base),
            ],
            rows: $rows,
            totals: ['group' => 'Total', ...$this->totals($rows, ['net_sales', 'refunds', 'net'])],
            notes: [self::ONCE." Lines are before tax, after their share of the document's own discount; delivery charges are no product's. A category or brand is the item's now."],
        );
    }
}
