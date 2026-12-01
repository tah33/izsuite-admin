<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\EcommerceCart;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Abandoned Cart Report (Doc 19 section 19.41 - Phase J5a): each cart last
 * abandoned in a period - by the business's days, oldest first - at the
 * storefronts of the user's locations: its customer as checkout learnt them,
 * storefront, how many products it held and what it came to as last priced,
 * in its own currency, whether they agreed to marketing, its recovery e-mail,
 * and where it stands now - placed (recovered, after its e-mail) opening its
 * order. A cart is never an order or a sale (19.43).
 */
class EcommerceAbandonedCartsReport extends EcommerceReport
{
    private const NOW = [EcommerceCart::ABANDONED => 'Abandoned', EcommerceCart::ACTIVE => 'Active again', EcommerceCart::EXPIRED => 'Expired'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        [$from, $to] = $this->instants($workspace, $filters);
        $rows        = [];
        $recovered   = [];

        foreach ($this->ecommerce->abandonedCarts($workspace, $from, $to, $filters) as $cart) {
            $won    = $cart->status === EcommerceCart::CONVERTED && $cart->recovery_sent_at && $cart->converted_at && $cart->converted_at >= $cart->recovery_sent_at;
            $now    = $cart->status === EcommerceCart::CONVERTED ? ($won ? 'Recovered' : 'Placed').($cart->order_number ? " {$cart->order_number}" : '') : (self::NOW[$cart->status] ?? ucfirst($cart->status));
            $value  = Decimal::round(Decimal::of($cart->grand_total));
            $rows[] = [
                'date'       => $this->dayOf($workspace, $cart->abandoned_at),
                'customer'   => trim((string) $cart->customer_name) ?: 'Not known',
                'email'      => (string) $cart->customer_email,
                'storefront' => $cart->storefront_name,
                'items'      => Decimal::round(Decimal::of($cart->items ?? '0'), 3),
                'currency'   => $cart->currency,
                'value'      => $value,
                'marketing'  => $cart->marketing ? 'Yes' : 'No',
                'recovery'   => $cart->recovery_sent_at ? $this->dayOf($workspace, $cart->recovery_sent_at) : null,
                'now'        => $now,
                'link'       => $cart->order_id ? "/ecommerce/orders/{$cart->order_id}" : null,
            ];

            if ($won) {
                $recovered[] = ['currency' => $cart->currency, 'value' => $value];
            }
        }

        // Totals and headline figures while every cart is in one currency.
        $currency = count(array_unique(array_column($rows, 'currency'))) === 1 ? $rows[0]['currency'] : null;
        $sums     = $this->totals($rows, ['value']);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Abandoned Cart Report',
            period: $this->scope($filters),
            // Where it stands now beside its customer, in sight on a laptop's screen.
            columns: [
                $this->column('date', 'Abandoned', 'date'),
                $this->column('customer', 'Customer'),
                $this->column('now', 'Now'),
                $this->column('email', 'E-mail'),
                $this->column('storefront', 'Storefront'),
                $this->column('items', 'Items', 'number'),
                $this->column('currency', 'Currency'),
                $this->column('value', 'Value', 'money'),
                $this->column('marketing', 'Marketing'),
                $this->column('recovery', 'Recovery Sent', 'date'),
            ],
            rows: $rows,
            totals: $currency ? ['date' => 'Total', 'items' => array_reduce($rows, fn (string $sum, array $row) => bcadd($sum, $row['items'], 3), '0.000'), 'currency' => $currency, 'value' => $sums['value']] : [],
            summary: $currency ? [
                ['label' => 'Value Abandoned', 'value' => $sums['value'], 'currency' => $currency],
                ['label' => 'Value Recovered', 'value' => $this->totals($recovered, ['value'])['value'], 'currency' => $currency],
            ] : [],
            notes: [
                "Each cart last abandoned in the period, by the business's days - unused for Settings → eCommerce's hours - with its customer as checkout learnt them, and what it came to as last priced, the way the store showed prices, in its own currency. Marketing says whether its customer agreed to it: a recovery e-mail goes only to those who did.",
                'Now is where it stands today: Recovered when it was placed after its recovery e-mail, Placed when without one - each opening its order - Active again when used since, Expired once its days ran out. A cart is never an order or a sale.',
            ],
        );
    }
}
