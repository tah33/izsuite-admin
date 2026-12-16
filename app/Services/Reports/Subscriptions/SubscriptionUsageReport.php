<?php

namespace App\Services\Reports\Subscriptions;

use App\Enums\SalesDocumentStatus;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\CustomerUsageRecord;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Usage Summary (Doc 20 section 20.35 - Phase J3b): the usage recorded for
 * days in the period, by metric unless by customer or subscription - and
 * metric, each in its own unit: pending, approved, invoiced, rejected and
 * reversed, as each subscription's usage shows it - and the usage charges
 * on the invoices Subscriptions made in the period, in the base currency.
 */
class SubscriptionUsageReport extends SubscriptionReport
{
    /** Its groupings: the first unless asked. */
    public const GROUPS = ['metric' => 'Metric', 'customer' => 'Customer', 'subscription' => 'Subscription'];

    /** The quantities, by usage as it is shown. */
    private const SHOWN = [
        CustomerUsageRecord::PENDING => 'pending', CustomerUsageRecord::APPROVED => 'approved', CustomerUsageRecord::INVOICED => 'invoiced',
        CustomerUsageRecord::REJECTED => 'rejected', CustomerUsageRecord::REVERSED => 'reversed',
    ];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by      = array_key_exists($filters['group_by'], self::GROUPS) ? $filters['group_by'] : 'metric';
        $base    = $workspace->base_currency;
        $app     = $this->appId($workspace);
        $blank   = ['pending' => '0.000', 'approved' => '0.000', 'invoiced' => '0.000', 'rejected' => '0.000', 'reversed' => '0.000', 'charged' => '0.00'];
        $rows    = [];
        $counted = ['records' => 0, 'pending' => 0, 'closed' => 0];

        foreach ($this->reports->usage($workspace, $filters['from'], $filters['to'], $filters) as $record) {
            $shown          = self::SHOWN[$this->shown($record)] ?? 'pending';
            $key            = $this->place($rows, $by, $record, $blank);
            $rows[$key][$shown] = bcadd($rows[$key][$shown], Decimal::of($record->quantity), 3);
            $counted['records']++;
            $counted['pending'] += $shown === 'pending' ? 1 : 0;
            $counted['closed']  += in_array($shown, ['rejected', 'reversed'], true) ? 1 : 0;
        }

        foreach ($app === null ? [] : $this->reports->usageLines($workspace, $app, $filters['from'], $filters['to'], $filters) as $line) {
            $key                   = $this->place($rows, $by, $line, $blank);
            $rows[$key]['charged'] = $this->add($rows[$key]['charged'], $this->figures->lineNet($line));
        }

        uasort($rows, fn (array $a, array $b) => [$a['group'], $a['metric']] <=> [$b['group'], $b['metric']]);
        $rows    = array_values($rows);
        $charged = $this->totals($rows, ['charged'])['charged'];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Usage Summary',
            period: $this->scope($filters),
            columns: array_values(array_filter([
                $this->column('group', self::GROUPS[$by]),
                $by === 'metric' ? null : $this->column('metric', 'Metric'),
                $this->column('pending', 'Pending', 'number'),
                $this->column('approved', 'Approved', 'number'),
                $this->column('invoiced', 'Invoiced', 'number'),
                $this->column('rejected', 'Rejected', 'number'),
                $this->column('reversed', 'Reversed', 'number'),
                $this->column('charged', 'Charged in Period', 'money', $base),
            ])),
            rows: array_map(fn (array $row) => $by === 'metric' ? array_diff_key($row, ['metric' => true]) : $row, $rows),
            totals: $rows === [] ? [] : ['group' => 'Total', 'charged' => $charged],
            summary: [
                ['label' => 'Usage Records', 'value' => (string) $counted['records'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Pending Approval', 'value' => (string) $counted['pending'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Rejected or Reversed', 'value' => (string) $counted['closed'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Charged in Period', 'value' => $charged, 'currency' => $base],
            ],
            notes: [
                "The usage recorded for days in the period, each metric in its own unit, by metric unless told - or by customer or subscription, and metric. Pending: waiting to be approved; Approved: approved, not yet invoiced; Invoiced: billed on an invoice that stands; Rejected and Reversed: not to be billed - why is on its subscription's usage.",
                "Charged in Period: the usage charges - over what its plan includes - on the invoices Subscriptions made dated in the period, before tax, in the base currency at each invoice's rate, whichever days' usage they bill: a plan billed in advance charges a period's usage on its next period's invoice.",
            ],
        );
    }

    /** A record's usage as its subscription shows it: invoiced - approved, and billed on an invoice that stands - else its status. */
    private function shown(object $record): string
    {
        return $record->status === CustomerUsageRecord::APPROVED && $record->billed_status === CustomerSubscriptionPeriod::INVOICED
            && $record->invoice_id !== null && $record->invoice_status !== SalesDocumentStatus::Void->value
            ? CustomerUsageRecord::INVOICED
            : $record->status;
    }

    /** The key of $rows' row - grouped $by, made from $blank if new - a usage record or usage charge $of falls in. */
    private function place(array &$rows, string $by, object $of, array $blank): string
    {
        $metric = $of->usage_metric_id === null ? 'A removed metered line' : "{$of->metric_name} ({$of->metric_unit})";
        [$key, $label, $link] = match ($by) {
            'customer'     => ['customer:'.($of->contact_id ?? 0), $of->contact_name ?? 'Removed', $of->contact_name !== null ? "/contacts/{$of->contact_id}" : null],
            'subscription' => ['subscription:'.($of->subscription_id ?? 0), $of->number ?? 'Removed', $of->subscription_id !== null ? "/subscriptions/{$of->subscription_id}" : null],
            default        => ['', $metric, null],
        };
        $key .= '|metric:'.($of->usage_metric_id ?? 0);
        $rows[$key] ??= ['group' => $label, 'metric' => $metric, ...$blank, 'link' => $link];

        return $key;
    }
}
