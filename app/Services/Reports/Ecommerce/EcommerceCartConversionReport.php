<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\EcommerceCart;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Cart Conversion Rate (Doc 19 section 19.41 - Phase J5a): the carts started
 * in a period - by the business's days - each where it stands now, by month
 * (to start, every one of the range), week, day or storefront: how many,
 * how many reached checkout, were abandoned, were placed - and of those, how
 * many after a recovery e-mail - and the share placed, of all and of those
 * that reached checkout. A cart is never an order or a sale (19.43).
 */
class EcommerceCartConversionReport extends EcommerceReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['month' => 'Month', 'week' => 'Week', 'day' => 'Day', 'storefront' => 'Storefront'];

    private const BLANK = ['carts' => 0, 'checkout' => 0, 'abandoned' => 0, 'placed' => 0, 'recovered' => 0];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by          = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'month';
        [$from, $to] = $this->instants($workspace, $filters);
        $rows        = $this->periodRows($filters, $by, self::BLANK);

        foreach ($this->ecommerce->cartsStarted($workspace, $from, $to, $filters) as $cart) {
            if ($by === 'storefront') {
                [$key, $label, $order] = ["storefront:{$cart->storefront_id}", $cart->storefront_name, ''];
            } else {
                $key = $this->period->bucket($this->dayOf($workspace, $cart->created_at), $by, $filters['week_start'] ?? null);
                [$label, $order] = [$this->period->label($key, $by, $filters['date_format'] ?? null), $key];
            }

            $placed = $cart->status === EcommerceCart::CONVERTED;
            $rows[$key] ??= ['group' => $label, 'order' => $order, ...self::BLANK];
            $rows[$key]['carts']++;
            $rows[$key]['checkout']  += $placed || $cart->customer_email || $cart->storefront_customer_id ? 1 : 0;
            $rows[$key]['abandoned'] += $cart->abandoned_at ? 1 : 0;
            $rows[$key]['placed']    += $placed ? 1 : 0;
            $rows[$key]['recovered'] += $placed && $cart->recovery_sent_at && $cart->converted_at >= $cart->recovery_sent_at ? 1 : 0;
        }

        $totals = $this->rates(['group' => 'Total', ...array_map(fn (string $key) => array_sum(array_column($rows, $key)), array_combine(array_keys(self::BLANK), array_keys(self::BLANK)))]);
        $rows   = $this->sorted(array_map(fn (array $row) => $this->rates($row), $rows), $by, 'carts');

        return new ReportTable(
            title: $filters['report_name'] ?? 'Cart Conversion Rate',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('carts', 'Carts Started', 'number'),
                $this->column('checkout', 'Reached Checkout', 'number'),
                $this->column('abandoned', 'Abandoned', 'number'),
                $this->column('placed', 'Placed', 'number'),
                $this->column('recovered', 'Recovered', 'number'),
                $this->column('rate', 'Conversion Rate', 'percent'),
                $this->column('checkout_rate', 'Checkout Conversion', 'percent'),
            ],
            rows: $rows,
            totals: $totals,
            notes: [
                "The carts started in the period, by the business's days, each where it stands now. A cart reached checkout once its customer was signed in or gave their e-mail there; Abandoned counts those left unused for Settings → eCommerce's hours, used again since or not; Recovered those placed after their recovery e-mail.",
                'The Conversion Rate is the share of the carts started that were placed; the Checkout Conversion, of those that reached checkout. A cart is never an order or a sale.',
            ],
        );
    }

    /** A row's - or the totals' - conversion rates. */
    private function rates(array $row): array
    {
        return [...$row, 'rate' => $this->share($row['placed'], $row['carts']), 'checkout_rate' => $this->share($row['placed'], $row['checkout'])];
    }
}
