<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Estimated Online Sales Margin (Doc 19 section 19.41 - Phase J5b), where
 * items' costs are known: the products the online orders' invoices sold in a
 * period less those their credit notes credited - net quantity and net
 * sales before tax, in the base currency - less each item's purchase price
 * now times that quantity. A product without one shows no cost, and the
 * totals leave it out. An estimate, not a Profit and Loss Statement (19.41:
 * Profit and Loss remains part of Accounting). Each row opens its item.
 */
class EcommerceMarginReport extends EcommerceReport
{
    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $base = $workspace->base_currency;
        $rows = [];

        foreach ($this->lineRows($workspace, $filters, 'product') as $row) {
            $quantity = bcsub($row['quantity'], $row['refunded_quantity'], 3);
            $cost     = $row['unit_cost'] === null ? null : Decimal::round(bcmul((string) $row['unit_cost'], $quantity, 10));
            $rows[]   = [
                'group'    => $row['group'],
                'quantity' => $quantity,
                'net'      => $row['net'],
                'cost'     => $cost,
                'margin'   => $cost === null ? null : $this->subtract($row['net'], $cost),
                'percent'  => $cost === null ? null : $this->percent($this->subtract($row['net'], $cost), $row['net']),
                'link'     => $row['link'],
            ];
        }

        usort($rows, fn (array $a, array $b) => bccomp($b['net'], $a['net'], 2) ?: strcmp($a['group'], $b['group']));
        $costed = array_values(array_filter($rows, fn (array $row) => $row['cost'] !== null));
        $totals = $this->totals($costed, ['net', 'cost', 'margin']);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Estimated Online Sales Margin',
            period: $this->scope($filters),
            columns: [
                $this->column('group', 'Product'),
                $this->column('quantity', 'Net Quantity', 'number'),
                $this->column('net', 'Net Sales', 'money', $base),
                $this->column('cost', 'Estimated Cost', 'money', $base),
                $this->column('margin', 'Estimated Margin', 'money', $base),
                $this->column('percent', 'Margin %', 'percent'),
            ],
            rows: $rows,
            totals: ['group' => count($costed) < count($rows) ? 'Total of products with a cost' : 'Total', ...$totals, 'percent' => $this->percent($totals['margin'], $totals['net'])],
            summary: [
                ['label' => 'Net Sales With a Cost', 'value' => $totals['net'], 'currency' => $base],
                ['label' => 'Estimated Margin', 'value' => $totals['margin'], 'currency' => $base],
            ],
            notes: array_values(array_filter([
                self::ONCE." Sales before tax, in {$base}, less refunds; delivery is no product's. Each product's cost is its item's purchase price now times the net quantity: an estimate, not a Profit and Loss Statement.",
                count($costed) < count($rows) ? 'Products without a purchase price show no cost or margin, and the totals leave them out.' : null,
            ])),
        );
    }
}
