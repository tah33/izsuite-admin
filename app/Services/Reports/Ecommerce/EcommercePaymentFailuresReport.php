<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;
use Carbon\CarbonImmutable;

/**
 * Payment Failures (Doc 19 section 19.41 - Phase J4a): each time an online
 * order's payment was marked failed in a period - or not received, after
 * its customer reported paying through its payment link - by the business's
 * days, oldest first: its order and customer, the payment method it was by,
 * what the order still owed in its own currency, why, who marked it, and
 * where its payment stands now.
 */
class EcommercePaymentFailuresReport extends EcommerceReport
{
    public function build(Workspace $workspace, array $filters): ReportTable
    {
        [$from, $to] = $this->instants($workspace, $filters);
        $zone        = $this->calendar->timezone($workspace);
        $statuses    = EcommerceOrdersByStatusReport::GROUPS['payment_status'][2];
        $rows        = [];

        foreach ($this->ecommerce->failures($workspace, $from, $to, $filters) as $failure) {
            $method = trim((string) $failure->method_name) ?: 'Not known';
            $rows[] = [
                'date'     => CarbonImmutable::parse($failure->created_at, 'UTC')->setTimezone($zone)->toDateString(),
                'order'    => $failure->order_number,
                'customer' => $this->decoded($failure->customer)['name'] ?? '',
                'method'   => $failure->reported ? "{$method} - reported paid" : $method,
                'owed'     => $failure->owed === null ? null : Decimal::round(Decimal::of($failure->owed)),
                'currency' => $failure->currency,
                'reason'   => $failure->reason ?? 'Not recorded',
                'by'       => trim("{$failure->marker_first_name} {$failure->marker_last_name}") ?: 'Not recorded',
                'now'      => $statuses[$failure->payment_status] ?? ucwords(str_replace('_', ' ', (string) $failure->payment_status)),
                'link'     => "/ecommerce/orders/{$failure->order_id}",
            ];
        }

        $currency = count(array_unique(array_column($rows, 'currency'))) === 1 ? $rows[0]['currency'] : null;

        return new ReportTable(
            title: $filters['report_name'] ?? 'Payment Failures',
            period: $this->scope($filters),
            columns: [
                $this->column('date', 'Date', 'date'),
                $this->column('order', 'Order'),
                $this->column('customer', 'Customer'),
                $this->column('method', 'Payment Method'),
                $this->column('currency', 'Currency'),
                $this->column('owed', 'Owed', 'money'),
                $this->column('reason', 'Why'),
                $this->column('by', 'Marked By'),
                $this->column('now', 'Payment Now'),
            ],
            rows: $rows,
            // The total owed while every failure is in one currency.
            totals: $currency ? ['date' => 'Total', 'owed' => $this->totals($rows, ['owed'])['owed'], 'currency' => $currency] : [],
            notes: [
                "Each time an online order's payment was marked failed, by the business's days - \"reported paid\" when it was not received after its customer reported paying through its payment link. Owed is what the order still owed then, in its own currency; Payment Now is where its payment stands today.",
            ],
        );
    }
}
