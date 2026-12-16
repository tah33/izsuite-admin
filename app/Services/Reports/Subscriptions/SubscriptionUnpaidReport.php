<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Unpaid Subscription Invoices (Doc 20 section 20.35 - Phase J3a): the
 * Subscriptions app's issued invoices with something left to pay today, by
 * how long past their due day - as Outstanding Invoices counts them - by
 * customer unless told, or subscription, the most owed first: in the base
 * currency at each invoice's rate.
 */
class SubscriptionUnpaidReport extends SubscriptionReport
{
    /** Its groupings: the first unless asked. */
    public const GROUPS = ['customer' => 'Customer', 'subscription' => 'Subscription'];

    /** Sales' aging groups, by their columns. */
    private const AGES = ['Not Due' => 'not_due', '1-30 Days Overdue' => 'days_30', '31-60 Days Overdue' => 'days_60', '61-90 Days Overdue' => 'days_90', 'More Than 90 Days Overdue' => 'older'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by       = array_key_exists($filters['group_by'], self::GROUPS) ? $filters['group_by'] : 'customer';
        $base     = $workspace->base_currency;
        $today    = $this->calendar->today($workspace)->toDateString();
        $app      = $this->appId($workspace);
        $invoices = $app === null ? collect() : $this->reports->unpaidInvoices($workspace, $app, $filters);
        $billed   = [];
        $blank    = ['invoices' => 0, ...array_fill_keys(array_values(self::AGES), '0.00'), 'total' => '0.00'];
        $rows     = [];

        if ($by === 'subscription') {
            foreach ($this->reports->invoicePeriods($workspace, $invoices->map(fn (object $invoice) => (int) $invoice->id)->all()) as $period) {
                $billed[(int) $period->sales_document_id][(int) $period->subscription_id] = $period->number;
            }
        }

        foreach ($invoices as $invoice) {
            $owed                 = $this->figures->base($invoice->balance_due, $invoice->exchange_rate);
            $age                  = self::AGES[$this->figures->agingGroup($this->figures->daysOverdue($this->dayOn($invoice->due_date), $today))];
            [$key, $label, $link] = $by === 'customer'
                ? ['customer:'.($invoice->contact_id ?? 0), $invoice->contact_name ?? 'Removed', $invoice->contact_name !== null ? "/contacts/{$invoice->contact_id}" : null]
                : $this->billedBy($billed[(int) $invoice->id] ?? []);
            $rows[$key]         ??= ['group' => $label, 'order' => '', ...$blank, 'link' => $link];
            $rows[$key]['invoices']++;
            $rows[$key][$age]     = $this->add($rows[$key][$age], $owed);
            $rows[$key]['total']  = $this->add($rows[$key]['total'], $owed);
        }

        $rows    = $this->sorted($rows, $by, 'total');
        $totals  = ['group' => 'Total', ...array_map(fn (string $key) => $key === 'invoices' ? array_sum(array_column($rows, $key)) : Decimal::sum(array_column($rows, $key)), array_combine(array_keys($blank), array_keys($blank)))];
        $overdue = $this->subtract($totals['total'], $totals['not_due']);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Unpaid Subscription Invoices',
            period: 'As they stand on '.$this->day($today, $filters).$this->onPlan($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('invoices', 'Invoices', 'number'),
                $this->column('not_due', 'Not Due', 'money', $base),
                $this->column('days_30', '1-30 Days', 'money', $base),
                $this->column('days_60', '31-60 Days', 'money', $base),
                $this->column('days_90', '61-90 Days', 'money', $base),
                $this->column('older', 'Over 90 Days', 'money', $base),
                $this->column('total', 'Total', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : $totals,
            summary: [
                ['label' => 'Unpaid', 'value' => $totals['total'], 'currency' => $base],
                ['label' => 'Overdue', 'value' => $overdue, 'currency' => $base],
                ['label' => 'Unpaid Invoices', 'value' => (string) $totals['invoices'], 'currency' => null, 'type' => 'number'],
            ],
            notes: [
                "Each invoice Subscriptions made and issued with something left to pay today, by how many days past its due day, as Outstanding Invoices counts them - not due yet on its due day itself. What is left to pay, tax included, in the base currency at the invoice's own rate.",
                'By subscription, an invoice billing several of a customer\'s subscriptions together is a row of them all.',
            ],
        );
    }

    /** @return array{0: string, 1: string, 2: ?string} the subscriptions an invoice bills, as a group: its key, label and the page it opens */
    private function billedBy(array $subscriptions): array
    {
        ksort($subscriptions);

        return match (count($subscriptions)) {
            0       => ['subscription:none', 'No subscription', null],
            1       => ['subscription:'.array_key_first($subscriptions), reset($subscriptions), '/subscriptions/'.array_key_first($subscriptions)],
            default => ['subscription:'.implode(',', array_keys($subscriptions)), implode(', ', $subscriptions), null],
        };
    }
}
