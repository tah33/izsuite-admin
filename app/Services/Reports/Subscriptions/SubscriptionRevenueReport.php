<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Subscription Revenue Summary (Doc 20 section 20.35 - Phase J1): the
 * invoices the Subscriptions app made, issued in a period, less their credit
 * notes - by month unless by week, day, customer or location; every period
 * of the range shows, a quiet one too. Revenue by Customer is it grouped by
 * customer (ReportCatalog::GROUPED). Each invoice in the base currency at its
 * own rate, by its date; each credit note by its own.
 */
class SubscriptionRevenueReport extends SubscriptionReport
{
    /** Its groupings: the first unless asked. */
    public const GROUPS = ['month' => 'Month', 'week' => 'Week', 'day' => 'Day', 'customer' => 'Customer', 'location' => 'Location'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by       = array_key_exists($filters['group_by'], self::GROUPS) ? $filters['group_by'] : 'month';
        $appId    = $this->appId($workspace);
        $invoices = $appId ? $this->reports->invoices($workspace, $appId, $filters['from'], $filters['to'], $filters) : collect();
        $credits  = $appId ? $this->reports->credits($workspace, $appId, $filters['from'], $filters['to'], $filters) : collect();
        $blank    = ['invoices' => 0, 'net' => '0.00', 'tax' => '0.00', 'total' => '0.00', 'credits' => '0.00'];
        $rows     = $this->periodRows($filters, $by, $blank);
        $base     = $workspace->base_currency;

        foreach ([[$invoices, false], [$credits, true]] as [$documents, $credit]) {
            foreach ($documents as $document) {
                [$key, $label, $order, $link] = $this->documentGroup($filters, $by, $document);
                $rows[$key] ??= ['group' => $label, 'order' => $order, ...$blank, 'link' => $link];

                if ($credit) {
                    $rows[$key]['credits'] = $this->add($rows[$key]['credits'], (string) $document->base_net_total);

                    continue;
                }

                $rows[$key]['invoices']++;
                $rows[$key]['net']   = $this->add($rows[$key]['net'], (string) $document->base_net_total);
                $rows[$key]['tax']   = $this->add($rows[$key]['tax'], (string) $document->base_tax_total);
                $rows[$key]['total'] = $this->add($rows[$key]['total'], (string) $document->base_grand_total);
            }
        }

        $rows = $this->sorted(array_map(fn (array $row) => [
            ...$row,
            'average' => $this->averaged($row['net'], $row['invoices']),
            'revenue' => $this->subtract($row['net'], $row['credits']),
        ], $rows), $by, 'revenue');
        $totals  = $this->totals($rows, ['net', 'tax', 'total', 'credits', 'revenue']);
        $count   = array_sum(array_column($rows, 'invoices'));
        $average = $this->averaged($totals['net'], $count);
        $columns = array_values(array_filter([
            $this->column('group', self::GROUPS[$by]),
            $this->column('invoices', 'Invoices', 'number'),
            $this->column('net', 'Before Tax', 'money', $base),
            $this->taxesShown($workspace) ? $this->column('tax', 'Tax', 'money', $base) : null,
            $this->column('total', 'Total', 'money', $base),
            $this->column('average', 'Average Invoice', 'money', $base),
            $this->column('credits', 'Credits', 'money', $base),
            $this->column('revenue', 'Net Revenue', 'money', $base),
        ]));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Subscription Revenue Summary',
            period: $this->between($filters),
            columns: $columns,
            rows: array_map(fn (array $row) => array_intersect_key($row, array_flip([...array_column($columns, 'key'), 'link'])), $rows),
            totals: array_intersect_key(['group' => 'Total', 'invoices' => $count, ...$totals, 'average' => $average], array_flip(array_column($columns, 'key'))),
            summary: [
                ['label' => 'Invoiced Before Tax', 'value' => $totals['net'], 'currency' => $base],
                ['label' => 'Credits', 'value' => $totals['credits'], 'currency' => $base],
                ['label' => 'Net Revenue', 'value' => $totals['revenue'], 'currency' => $base],
                ['label' => 'Average Invoice', 'value' => $average ?? '0.00', 'currency' => $base],
            ],
            notes: [self::ONCE, 'Net Revenue is before tax: invoiced less credited.'],
            chart: in_array($by, self::PERIODS, true) ? ['label' => 'group', 'value' => 'revenue'] : null,
        );
    }

    /** @return array{0: string, 1: string, 2: string, 3: ?string} where a document falls grouped $by: its key, label, where it sorts and the page it opens */
    private function documentGroup(array $filters, string $by, object $document): array
    {
        if (in_array($by, self::PERIODS, true)) {
            $key = $this->period->bucket((string) $document->document_date, $by, $filters['week_start'] ?? null);

            return [$key, $this->period->label($key, $by, $filters['date_format'] ?? null), $key, null];
        }

        return $by === 'customer'
            ? ['customer:'.($document->contact_id ?? 0), $document->contact_name ?? 'Removed', '', $document->contact_name !== null ? "/contacts/{$document->contact_id}" : null]
            : ['location:'.($document->location_id ?? 0), $document->location_name ?? 'No location', '', null];
    }
}
