<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Revenue by Plan (Doc 20 section 20.35 - Phase J1): the Subscriptions app's
 * invoices issued in a period, line by line, by the plan each line's billing
 * period was billed on - its recurring charges, one-time charges, and part
 * periods and changes - less what their credit notes credited, biggest
 * first. Each line after its share of its document's discount, before tax,
 * in the base currency at its document's rate. A line on no billing period
 * - added by hand - is "Not on a plan".
 */
class SubscriptionRevenueByPlanReport extends SubscriptionReport
{
    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $appId  = $this->appId($workspace);
        $lines  = $appId ? $this->reports->invoiceLines($workspace, $appId, $filters['from'], $filters['to'], $filters) : collect();
        $credit = $appId ? $this->reports->creditLines($workspace, $appId, $filters['from'], $filters['to'], $filters) : collect();
        $blank  = ['subscriptions' => [], 'recurring' => '0.00', 'once' => '0.00', 'other' => '0.00', 'invoiced' => '0.00', 'credits' => '0.00'];
        $base   = $workspace->base_currency;
        $rows   = [];
        $billed = [];

        foreach ($lines as $line) {
            $key  = $this->rowFor($rows, $line, $blank);
            $net  = $this->figures->lineNet($line);
            $kind = match ($line->charge) {
                'period', 'usage' => 'recurring',
                'once'            => 'once',
                default           => 'other',
            };

            $rows[$key][$kind]       = $this->add($rows[$key][$kind], $net);
            $rows[$key]['invoiced']  = $this->add($rows[$key]['invoiced'], $net);

            if ($line->customer_subscription_id !== null) {
                $rows[$key]['subscriptions'][$line->customer_subscription_id] = true;
                $billed[$line->customer_subscription_id]                     = true;
            }
        }

        foreach ($credit as $line) {
            $key                    = $this->rowFor($rows, $line, $blank);
            $rows[$key]['credits'] = $this->add($rows[$key]['credits'], $this->figures->lineNet($line));
        }

        $rows   = $this->sorted(array_map(fn (array $row) => [
            ...$row,
            'subscriptions' => count($row['subscriptions']),
            'revenue'       => $this->subtract($row['invoiced'], $row['credits']),
        ], $rows), 'plan', 'revenue');
        $totals = $this->totals($rows, ['recurring', 'once', 'other', 'invoiced', 'credits', 'revenue']);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Revenue by Plan',
            period: $this->between($filters),
            columns: [
                $this->column('group', 'Plan'),
                $this->column('subscriptions', 'Subscriptions', 'number'),
                $this->column('recurring', 'Recurring', 'money', $base),
                $this->column('once', 'One-Time', 'money', $base),
                $this->column('other', 'Part Periods and Changes', 'money', $base),
                $this->column('invoiced', 'Invoiced', 'money', $base),
                $this->column('credits', 'Credits', 'money', $base),
                $this->column('revenue', 'Net Revenue', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : ['group' => 'Total', 'subscriptions' => count($billed), ...$totals],
            summary: [
                ['label' => 'Invoiced Before Tax', 'value' => $totals['invoiced'], 'currency' => $base],
                ['label' => 'Credits', 'value' => $totals['credits'], 'currency' => $base],
                ['label' => 'Net Revenue', 'value' => $totals['revenue'], 'currency' => $base],
            ],
            notes: [
                self::ONCE,
                "Each line by the plan its billing period was billed on - a plan changed since keeps what it billed - after its share of its invoice's discount, before tax. Recurring: billing periods and last usage; One-Time: set-up and other one-time charges; Part Periods and Changes: days before a subscription's anchor, its changes' charges, a period's rest charged as it resumed, and lines added by hand. A credit note's line goes with the line it credits.",
                'Subscriptions: those invoiced in the period; a subscription moved to another plan is counted under each, once in the total.',
            ],
        );
    }

    /** $line's plan row in $rows - made from $blank the first time - by its key. */
    private function rowFor(array &$rows, object $line, array $blank): string
    {
        $key = 'plan:'.($line->customer_plan_id ?? 0);

        $rows[$key] ??= [
            'group' => $line->customer_plan_id === null ? 'Not on a plan' : $this->planName($line->plan_name, $line->plan_code),
            'order' => '',
            ...$blank,
            'link'  => $line->plan_name !== null ? "/subscriptions/plans/{$line->customer_plan_id}" : null,
        ];

        return $key;
    }
}
