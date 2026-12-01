<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\EcommerceOrder;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Payment Method Performance (Doc 19 section 19.41 - Phase J4a): the online
 * orders placed in a period - by the business's days - by the payment method
 * chosen at checkout, by the name it had then, each where it stands now: how
 * many, their value, how many are paid in full and their share of those not
 * cancelled, what their payments brought in, how often a payment was marked
 * failed, and how many were cancelled. The most used first.
 */
class EcommercePaymentMethodsReport extends EcommerceReport
{
    /** The payment statuses of an order paid in full - refunded since or not. */
    private const PAID = [EcommerceOrder::PAID, EcommerceOrder::PARTIALLY_REFUNDED, EcommerceOrder::REFUNDED];

    private const BLANK = ['orders' => 0, 'value' => '0.00', 'paid' => 0, 'received' => '0.00', 'failures' => 0, 'cancelled' => 0];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        [$from, $to] = $this->instants($workspace, $filters);
        $base        = $workspace->base_currency;
        $rows        = [];

        foreach ($this->ecommerce->placed($workspace, $from, $to, $filters) as $order) {
            $name = trim((string) ($this->decoded($order->payment_snapshot)['name'] ?? ''));
            $key  = 'method:'.mb_strtolower($name);
            $rows[$key] ??= ['group' => $name === '' ? 'No payment method' : $name, ...self::BLANK];
            $rows[$key]['orders']++;
            $rows[$key]['value']     = $this->add($rows[$key]['value'], (string) $order->base_grand_total);
            $rows[$key]['paid']     += in_array($order->payment_status, self::PAID, true) ? 1 : 0;
            $rows[$key]['received']  = $this->add($rows[$key]['received'], Decimal::round(Decimal::of($order->received ?? '0')));
            $rows[$key]['failures'] += (int) $order->payment_failures;
            $rows[$key]['cancelled'] += $order->status === EcommerceOrder::CANCELLED ? 1 : 0;
        }

        $rows   = $this->sorted(array_map(fn (array $row) => $this->rated($row), $rows), 'method', 'orders');
        $totals = $this->rated([
            'group'     => 'Total',
            ...array_map(fn (string $key) => array_sum(array_column($rows, $key)), ['orders' => 'orders', 'paid' => 'paid', 'failures' => 'failures', 'cancelled' => 'cancelled']),
            ...$this->totals($rows, ['value', 'received']),
        ]);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Payment Method Performance',
            period: $this->scope($filters),
            columns: [
                $this->column('group', 'Payment Method'),
                $this->column('orders', 'Orders', 'number'),
                $this->column('value', 'Order Value', 'money', $base),
                $this->column('paid', 'Paid in Full', 'number'),
                $this->column('paid_rate', 'Paid Rate', 'percent'),
                $this->column('received', 'Received', 'money', $base),
                $this->column('failures', 'Failures', 'number'),
                $this->column('cancelled', 'Cancelled', 'number'),
            ],
            rows: $rows,
            totals: $totals,
            summary: [
                ['label' => 'Order Value', 'value' => $totals['value'], 'currency' => $base],
                ['label' => 'Received', 'value' => $totals['received'], 'currency' => $base],
            ],
            notes: [
                "The orders placed in the period, by the business's days, by the payment method chosen at checkout - by the name it had then - each where it stands now; values in the base currency at each order's own rate.",
                'Paid in Full counts those paid in full, refunded since or not; the Paid Rate is their share of those not cancelled. Received is what their completed payments brought in - one reported through a payment link by another method counts for the method the order was placed with. Failures counts each time a payment was marked failed.',
            ],
        );
    }

    /** A row's - or the totals' - Paid Rate: its orders paid in full, of those not cancelled. */
    private function rated(array $row): array
    {
        return [...$row, 'paid_rate' => $this->share($row['paid'], $row['orders'] - $row['cancelled'])];
    }
}
