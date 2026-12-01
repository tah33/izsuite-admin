<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\EcommerceReturn;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Return and Refund Report (Doc 19 section 19.41 - Phase J5a): the returns
 * asked for in a period, each where it stands now, and the refunds made in
 * it - by the business's days - by month (to start, every one of the
 * range), week, day, storefront, why or what the customer would like (a
 * refund of the order itself, without a return, as one row of its own).
 * How many returns and products were asked back, completed, and rejected or
 * cancelled; how many refunds, what they credited, paid back and kept as the
 * customer's credit, in the base currency at each order's rate.
 */
class EcommerceReturnsRefundsReport extends EcommerceReport
{
    /** Each grouping's column heading - "return_reason" a key no other report groups by (see RunReportRequest). */
    public const GROUPS = ['month' => 'Month', 'week' => 'Week', 'day' => 'Day', 'storefront' => 'Storefront', 'return_reason' => 'Why', 'resolution' => 'Asked For'];

    private const BLANK = ['returns' => 0, 'items' => '0.000', 'completed' => 0, 'closed' => 0, 'refunds' => 0, 'credited' => '0.00', 'paid_back' => '0.00', 'kept' => '0.00'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by          = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'month';
        [$from, $to] = $this->instants($workspace, $filters);
        $base        = $workspace->base_currency;
        $rows        = $this->periodRows($filters, $by, self::BLANK);

        foreach ($this->ecommerce->returnsAsked($workspace, $from, $to, $filters) as $return) {
            [$key, $label, $order] = $this->placeOf($workspace, $filters, $by, $return);
            $rows[$key] ??= ['group' => $label, 'order' => $order, ...self::BLANK];
            $rows[$key]['returns']++;
            $rows[$key]['items']      = bcadd($rows[$key]['items'], Decimal::of($return->items ?? '0'), 3);
            $rows[$key]['completed'] += $return->status === EcommerceReturn::COMPLETED ? 1 : 0;
            $rows[$key]['closed']    += in_array($return->status, [EcommerceReturn::REJECTED, EcommerceReturn::CANCELLED], true) ? 1 : 0;
        }

        foreach ($this->ecommerce->refundsMade($workspace, $from, $to, $filters) as $refund) {
            [$key, $label, $order] = $this->placeOf($workspace, $filters, $by, $refund);
            $inBase = fn (mixed $amount) => Decimal::round(bcmul(Decimal::of($amount), (string) $refund->exchange_rate, 10));
            $rows[$key] ??= ['group' => $label, 'order' => $order, ...self::BLANK];
            $rows[$key]['refunds']++;
            $rows[$key]['credited']  = $this->add($rows[$key]['credited'], $inBase($refund->total));
            $rows[$key]['paid_back'] = $this->add($rows[$key]['paid_back'], $inBase($refund->refunded));
            $rows[$key]['kept']      = $this->add($rows[$key]['kept'], $inBase($refund->kept));
        }

        $totals = ['group' => 'Total', ...array_map(fn (string $key) => array_sum(array_column($rows, $key)), ['returns' => 'returns', 'completed' => 'completed', 'closed' => 'closed', 'refunds' => 'refunds']),
            'items' => array_reduce($rows, fn (string $sum, array $row) => bcadd($sum, $row['items'], 3), '0.000'), ...$this->totals($rows, ['credited', 'paid_back', 'kept'])];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Return and Refund Report',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('returns', 'Returns', 'number'),
                $this->column('items', 'Items Back', 'number'),
                $this->column('completed', 'Completed', 'number'),
                $this->column('closed', 'Rejected or Cancelled', 'number'),
                $this->column('refunds', 'Refunds', 'number'),
                $this->column('credited', 'Credited', 'money', $base),
                $this->column('paid_back', 'Paid Back', 'money', $base),
                $this->column('kept', 'Kept as Credit', 'money', $base),
            ],
            rows: $this->sorted($rows, $by, 'returns'),
            totals: $totals,
            summary: [
                ['label' => 'Credited', 'value' => $totals['credited'], 'currency' => $base],
                ['label' => 'Paid Back', 'value' => $totals['paid_back'], 'currency' => $base],
            ],
            notes: [
                "The returns asked for in the period, each where it stands now - Completed once refunded, replaced or repaired - and the refunds made in it, by the business's days; a refund of the order itself, without a return, counts by its own day, or as \"No return\" by why or what was asked for.",
                "Credited is what the refunds' credit notes credited, Paid Back what went back to the customer, and Kept as Credit what stays theirs - in the base currency at each order's rate.",
            ],
        );
    }

    /** @return array{0: string, 1: string, 2: string} where a return or refund falls grouped $by: its key, label, and where it sorts */
    private function placeOf(Workspace $workspace, array $filters, string $by, object $record): array
    {
        if (in_array($by, self::PERIODS, true)) {
            $key = $this->period->bucket($this->dayOf($workspace, $record->created_at), $by, $filters['week_start'] ?? null);

            return [$key, $this->period->label($key, $by, $filters['date_format'] ?? null), $key];
        }

        return match ($by) {
            'storefront'    => ["storefront:{$record->storefront_id}", $record->storefront_name ?? 'Removed', ''],
            'return_reason' => $record->reason ? ["reason:{$record->reason}", EcommerceReturn::REASON_WORDS[$record->reason] ?? ucfirst($record->reason), ''] : ['reason:', 'No return - the order refunded', ''],
            'resolution'    => $record->resolution ? ["resolution:{$record->resolution}", EcommerceReturn::RESOLUTION_WORDS[$record->resolution] ?? ucfirst($record->resolution), ''] : ['resolution:', 'No return - the order refunded', ''],
        };
    }
}
