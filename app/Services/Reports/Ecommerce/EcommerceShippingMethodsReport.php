<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\EcommerceOrder;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Shipping Method Performance (Doc 19 section 19.41 - Phase J4b): the online
 * orders placed in a period - by the business's days - that are shipped or
 * collected, cancelled ones aside, by their delivery: the shipping method,
 * or the pickup point, by the name it had at checkout. How many, what their
 * delivery was charged in the base currency (as the store showed it), how
 * many paid nothing for it, how many are delivered or collected now, and in
 * how many days from their placing on average. The most used first.
 */
class EcommerceShippingMethodsReport extends EcommerceReport
{
    /** The delivery statuses of an order delivered or collected whole - some returned since or not. */
    public const DELIVERED = [EcommerceOrder::DELIVERED, EcommerceOrder::FULFILLED, EcommerceOrder::PARTIALLY_RETURNED, EcommerceOrder::RETURNED];

    private const BLANK = ['orders' => 0, 'charged' => '0.00', 'free' => 0, 'delivered' => 0, 'waited' => 0];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        [$from, $to] = $this->instants($workspace, $filters);
        $base        = $workspace->base_currency;
        $rows        = [];

        foreach ($this->ecommerce->deliveries($workspace, $from, $to, $filters) as $order) {
            $name   = trim((string) ($this->decoded($order->delivery_snapshot)['name'] ?? ''));
            $pickup = $order->delivery === EcommerceOrder::PICKUP;
            $key    = mb_strtolower("{$order->delivery}:{$name}");

            $rows[$key] ??= ['group' => $pickup ? 'Pickup - '.($name ?: 'Not known') : ($name ?: 'Not known'), ...self::BLANK];
            $rows[$key]['orders']++;
            $rows[$key]['charged'] = $this->add($rows[$key]['charged'], Decimal::round(bcmul((string) $order->shipping_total, (string) $order->exchange_rate, 10)));
            $rows[$key]['free']   += Decimal::isZero((string) $order->shipping_total) ? 1 : 0;

            if (in_array($order->fulfilment_status, self::DELIVERED, true) && $order->completed_on) {
                $rows[$key]['delivered']++;
                $rows[$key]['waited'] += $this->daysBetween($this->dayOf($workspace, $order->placed_at), (string) $order->completed_on);
            }
        }

        // Totalled before the rows' days are averaged.
        $totals = $this->averages(['group' => 'Total', ...array_map(fn (string $key) => array_sum(array_column($rows, $key)), ['orders' => 'orders', 'free' => 'free', 'delivered' => 'delivered', 'waited' => 'waited']), ...$this->totals($rows, ['charged'])]);
        $rows   = $this->sorted(array_map(fn (array $row) => $this->averages($row), $rows), 'method', 'orders');

        return new ReportTable(
            title: $filters['report_name'] ?? 'Shipping Method Performance',
            period: $this->scope($filters),
            columns: [
                $this->column('group', 'Delivery Method'),
                $this->column('orders', 'Orders', 'number'),
                $this->column('charged', 'Delivery Charged', 'money', $base),
                $this->column('average', 'Average Charge', 'money', $base),
                $this->column('free', 'Free', 'number'),
                $this->column('delivered', 'Delivered', 'number'),
                $this->column('days', 'Days to Deliver', 'number'),
            ],
            rows: $rows,
            totals: $totals,
            summary: [['label' => 'Delivery Charged', 'value' => $totals['charged'], 'currency' => $base]],
            notes: [
                "The orders placed in the period, by the business's days, that are shipped or collected - cancelled ones aside - by the shipping method or pickup point chosen at checkout, by the name it had then; each where it stands now.",
                'Delivery Charged is what their delivery was charged, as the store showed it, in the base currency at their own rates; Free counts those charged nothing. Delivered counts those delivered or collected whole, and Days to Deliver is their average from the day each was placed to the day its last parcel arrived or was collected.',
            ],
        );
    }

    /** A row's - or the totals' - average charge and days to deliver; the days summed to get them, dropped. */
    private function averages(array $row): array
    {
        return [
            ...array_diff_key($row, ['waited' => true]),
            'average' => $this->averaged($row['charged'], $row['orders']),
            'days'    => $row['delivered'] > 0 ? Decimal::round(bcdiv((string) $row['waited'], (string) $row['delivered'], 4), 1) : null,
        ];
    }
}
