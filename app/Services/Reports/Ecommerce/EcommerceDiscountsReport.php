<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Discount and Promotion Usage (Doc 19 section 19.41 - Phase J4b): the
 * discounts - codes and automatic ones - the online orders placed in a
 * period took, by the business's days, cancelled orders aside: each by its
 * name and code as the order took it, its kind, how many orders took it,
 * what it gave in the base currency, those orders' value and the average
 * discount. The most given first.
 */
class EcommerceDiscountsReport extends EcommerceReport
{
    private const KINDS = ['percentage' => 'Percentage', 'amount' => 'Amount', 'free_shipping' => 'Free Shipping'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        [$from, $to] = $this->instants($workspace, $filters);
        $base        = $workspace->base_currency;
        $rows        = [];
        $orders      = [];

        foreach ($this->ecommerce->promotions($workspace, $from, $to, $filters) as $promotion) {
            $key = $promotion->ecommerce_discount_id ? "discount:{$promotion->ecommerce_discount_id}" : 'named:'.mb_strtolower("{$promotion->name}|{$promotion->code}");

            $rows[$key] ??= [
                'group' => $promotion->name, 'code' => $promotion->code ?: 'Automatic', 'kind' => self::KINDS[$promotion->kind] ?? ucwords(str_replace('_', ' ', $promotion->kind)),
                'orders' => 0, 'given' => '0.00', 'value' => '0.00',
            ];
            $rows[$key]['orders']++;
            $rows[$key]['given'] = $this->add($rows[$key]['given'], Decimal::round(bcmul((string) $promotion->off, (string) $promotion->exchange_rate, 10)));
            $rows[$key]['value'] = $this->add($rows[$key]['value'], (string) $promotion->base_grand_total);
            $orders[$promotion->order_id] = (string) $promotion->base_grand_total;
        }

        $rows   = $this->sorted(array_map(fn (array $row) => [...$row, 'average' => $this->averaged($row['given'], $row['orders'])], $rows), 'discount', 'given');
        $given  = $this->totals($rows, ['given'])['given'];
        $value  = Decimal::sum(array_values($orders));
        $count  = count($orders);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Discount and Promotion Usage',
            period: $this->scope($filters),
            columns: [
                $this->column('group', 'Discount'),
                $this->column('code', 'Code'),
                $this->column('kind', 'Kind'),
                $this->column('orders', 'Orders', 'number'),
                $this->column('given', 'Discount Given', 'money', $base),
                $this->column('value', 'Order Value', 'money', $base),
                $this->column('average', 'Average Discount', 'money', $base),
            ],
            rows: $rows,
            // Each order once, however many discounts it took.
            totals: ['group' => 'Total', 'orders' => $count, 'given' => $given, 'value' => $value, 'average' => $this->averaged($given, $count)],
            summary: [
                ['label' => 'Discount Given', 'value' => $given, 'currency' => $base],
                ['label' => 'Order Value', 'value' => $value, 'currency' => $base],
            ],
            notes: [
                "The discounts the orders placed in the period took, by the business's days - cancelled orders aside - each by its name and code as the order took it. Discount Given is what it took off, as the store showed prices, in the base currency at each order's own rate; Order Value is those orders' totals after their discounts.",
                'An order that took two discounts counts for each, and once in the totals. A discount given on an order by hand (Edit Orders) is no promotion, and not here.',
            ],
        );
    }
}
