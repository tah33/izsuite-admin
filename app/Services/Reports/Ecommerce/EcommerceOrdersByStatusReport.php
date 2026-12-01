<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Orders by Status (Doc 19 section 19.41 - Phase J3): the online orders
 * placed in a period - by the business's days - grouped by where each stands
 * now: its order status, payment status or delivery status, each in its own
 * order. How many, their share, and their value: each order's total in the
 * base currency at its own rate. Orders, not sales: an order is a sale once
 * its invoice is issued (eCommerce Sales Summary).
 */
class EcommerceOrdersByStatusReport extends EcommerceReport
{
    /** Each grouping - a key no other report groups by - its column heading, the order's column, and its statuses' names in their order. */
    public const GROUPS = [
        'order_status' => ['Order Status', 'status', [
            'pending' => 'Pending', 'confirmed' => 'Confirmed', 'on_hold' => 'On Hold', 'processing' => 'Processing', 'completed' => 'Completed', 'cancelled' => 'Cancelled',
        ]],
        'payment_status' => ['Payment Status', 'payment_status', [
            'unpaid' => 'Unpaid', 'pending' => 'Pending', 'authorised' => 'Authorised', 'partially_paid' => 'Partially Paid', 'paid' => 'Paid', 'failed' => 'Failed',
            'partially_refunded' => 'Partially Refunded', 'refunded' => 'Refunded',
        ]],
        'delivery_status' => ['Delivery Status', 'fulfilment_status', [
            'not_required' => 'Not Required', 'unfulfilled' => 'Unfulfilled', 'partially_fulfilled' => 'Partially Fulfilled', 'ready_for_pickup' => 'Ready for Pickup',
            'fulfilled' => 'Fulfilled', 'shipped' => 'Shipped', 'delivered' => 'Delivered', 'partially_returned' => 'Partially Returned', 'returned' => 'Returned',
        ]],
    ];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by                        = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'order_status';
        [$heading, $column, $names] = self::GROUPS[$by];
        [$from, $to]               = $this->instants($workspace, $filters);
        $base                      = $workspace->base_currency;
        $orders                    = $this->ecommerce->placed($workspace, $from, $to, $filters);
        $rows                      = [];

        foreach ($orders as $order) {
            $status        = (string) $order->{$column};
            $rows[$status] ??= ['group' => $names[$status] ?? ucwords(str_replace('_', ' ', $status)), 'orders' => 0, 'value' => '0.00'];
            $rows[$status]['orders']++;
            $rows[$status]['value'] = $this->add($rows[$status]['value'], (string) $order->base_grand_total);
        }

        // Each status in its own order - those of no order left out.
        $place = array_flip(array_keys($names));
        uksort($rows, fn (string $a, string $b) => ($place[$a] ?? PHP_INT_MAX) <=> ($place[$b] ?? PHP_INT_MAX) ?: strcmp($a, $b));

        $count = $orders->count();
        $rows  = array_values(array_map(fn (array $row) => [...$row, 'share' => $this->share($row['orders'], $count), 'average' => $this->averaged($row['value'], $row['orders'])], $rows));
        $value = $this->totals($rows, ['value'])['value'];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Orders by Status',
            period: $this->scope($filters),
            columns: [
                $this->column('group', $heading),
                $this->column('orders', 'Orders', 'number'),
                $this->column('share', 'Share', 'percent'),
                $this->column('value', 'Order Value', 'money', $base),
                $this->column('average', 'Average Order', 'money', $base),
            ],
            rows: $rows,
            totals: ['group' => 'Total', 'orders' => $count, 'share' => $count > 0 ? '100.0' : null, 'value' => $value, 'average' => $this->averaged($value, $count)],
            notes: [
                "The orders placed in the period, by the business's days, each where it stands now; its value is its total - delivery and tax included - in the base currency at its own rate.",
                'An order is not a sale until its invoice is issued: eCommerce Sales Summary counts those.',
            ],
        );
    }
}
