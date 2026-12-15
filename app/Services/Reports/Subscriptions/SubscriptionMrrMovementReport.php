<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * MRR Movement (Doc 20 section 20.35 - Phase J1): by month unless by week or
 * day, every period of the range - quiet ones too - the subscriptions made
 * active in it and the MRR they add, at their charges now; those that ended
 * - cancelled or expired, having been active - and the MRR they took, at
 * their charges as they ended; and the net. As Phase I1's Overview counts
 * new and ended ones, by the business's days; with today's MRR beside it.
 */
class SubscriptionMrrMovementReport extends SubscriptionReport
{
    /** Its groupings: the first unless asked. */
    public const GROUPS = ['month' => 'Month', 'week' => 'Week', 'day' => 'Day'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by            = array_key_exists($filters['group_by'], self::GROUPS) ? $filters['group_by'] : 'month';
        [$start, $end] = $this->instants($workspace, $filters);
        $new           = $this->reports->activated($workspace, $start, $end, $filters);
        $ended         = $this->reports->ended($workspace, $start, $end, $filters);
        $values        = $this->mrr->of($workspace, $new->concat($ended));
        $rows          = $this->periodRows($filters, $by, ['new' => 0, 'new_mrr' => '0.00', 'churned' => 0, 'churned_mrr' => '0.00']);
        $base          = $workspace->base_currency;

        foreach ([[$new, 'new'], [$ended, 'churned']] as [$subscriptions, $kind]) {
            foreach ($subscriptions as $subscription) {
                $key = $this->period->bucket($this->dayOf($workspace, (string) $subscription->happened_at), $by, $filters['week_start'] ?? null);

                if (! isset($rows[$key])) {
                    continue;
                }

                $rows[$key][$kind]++;
                $rows[$key]["{$kind}_mrr"] = $this->add($rows[$key]["{$kind}_mrr"], $values[(int) $subscription->id] ?? '0');
            }
        }

        $rows    = $this->sorted(array_map(fn (array $row) => [...$row, 'net' => $this->subtract($row['new_mrr'], $row['churned_mrr'])], $rows), $by, 'net');
        $totals  = $this->totals($rows, ['new_mrr', 'churned_mrr', 'net']);
        $now     = $this->mrr->total($this->mrr->of($workspace, $this->reports->billing($workspace, $filters)));
        $unrated = count(array_filter($values, fn (?string $value) => $value === null));

        return new ReportTable(
            title: $filters['report_name'] ?? 'MRR Movement',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('new', 'New', 'number'),
                $this->column('new_mrr', 'New MRR', 'money', $base),
                $this->column('churned', 'Ended', 'number'),
                $this->column('churned_mrr', 'Churned MRR', 'money', $base),
                $this->column('net', 'Net New MRR', 'money', $base),
            ],
            rows: $rows,
            totals: ['group' => 'Total', 'new' => array_sum(array_column($rows, 'new')), 'churned' => array_sum(array_column($rows, 'churned')), ...$totals],
            summary: [
                ['label' => 'New MRR', 'value' => $totals['new_mrr'], 'currency' => $base],
                ['label' => 'Churned MRR', 'value' => $totals['churned_mrr'], 'currency' => $base],
                ['label' => 'Net New MRR', 'value' => $totals['net'], 'currency' => $base],
                ['label' => 'MRR Now', 'value' => $now['total'], 'currency' => $base],
            ],
            notes: array_values(array_filter([
                "New: made active in the period - by hand, or as a trial ended - at their recurring charges now. Ended: cancelled or expired in it, having been active - a trial that ended without becoming so is not churn - at their charges as they ended. By the business's days.",
                self::MRR,
                $unrated > 0 ? "{$unrated} in a currency without a rate today ".($unrated === 1 ? 'is' : 'are').' counted without its MRR.' : null,
            ])),
            chart: ['label' => 'group', 'value' => 'net'],
        );
    }
}
