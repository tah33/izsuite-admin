<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\CustomerSubscription;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;
use Carbon\CarbonImmutable;

/**
 * Trial Conversion (Doc 20 section 20.35 - Phase J2b): the trials begun in
 * a period and how they went - converted, made active from it; not
 * converted, ended without it or cancelled in it; or still in trial - the
 * conversion rate of those whose trial is over, and the days converting
 * took; by month unless by week (every period of the range) or plan.
 */
class SubscriptionTrialsReport extends SubscriptionReport
{
    /** Its groupings: the first unless asked. */
    public const GROUPS = ['month' => 'Month', 'week' => 'Week', 'plan' => 'Plan'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by            = array_key_exists($filters['group_by'], self::GROUPS) ? $filters['group_by'] : 'month';
        $periods       = in_array($by, self::PERIODS, true);
        [$start, $end] = $this->instants($workspace, $filters);
        $blank         = ['trials' => 0, 'converted' => 0, 'lost' => 0, 'trialing' => 0, 'days' => 0];
        $rows          = $periods ? $this->periodRows($filters, $by, $blank) : [];

        foreach ($this->reports->trials($workspace, $start, $end, $filters) as $trial) {
            $began = $this->dayOf($workspace, (string) $trial->happened_at);

            if ($periods) {
                $key = $this->period->bucket($began, $by, $filters['week_start'] ?? null);

                if (! isset($rows[$key])) {
                    continue;
                }
            } else {
                [$key, $label, $link] = $this->subscriptionGroup($by, $trial);
                $rows[$key] ??= ['group' => $label, 'order' => '', ...$blank, 'link' => $link];
            }

            $rows[$key]['trials']++;

            if ($trial->activated_at !== null) {
                $rows[$key]['converted']++;
                $rows[$key]['days'] += (int) CarbonImmutable::parse($began)->diffInDays(CarbonImmutable::parse($this->dayOf($workspace, (string) $trial->activated_at)));
            } elseif ($trial->status === CustomerSubscription::TRIALING) {
                $rows[$key]['trialing']++;
            } else {
                $rows[$key]['lost']++;
            }
        }

        $totals = ['group' => 'Total', ...array_map(fn (string $key) => array_sum(array_column($rows, $key)), array_combine(array_keys($blank), array_keys($blank)))];
        $rows   = $this->sorted(array_map(fn (array $row) => $this->rated($row), $rows), $by, 'trials');
        $totals = $this->rated($totals);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Trial Conversion',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('trials', 'Trials', 'number'),
                $this->column('converted', 'Converted', 'number'),
                $this->column('lost', 'Not Converted', 'number'),
                $this->column('trialing', 'In Trial', 'number'),
                $this->column('rate', 'Conversion Rate', 'percent'),
                $this->column('average', 'Average Days to Convert', 'number'),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : $totals,
            summary: array_values(array_filter([
                ['label' => 'Trials', 'value' => (string) $totals['trials'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Converted', 'value' => (string) $totals['converted'], 'currency' => null, 'type' => 'number'],
                $totals['rate'] === null ? null : ['label' => 'Conversion Rate', 'value' => $totals['rate'], 'currency' => null, 'type' => 'percent'],
                $totals['average'] === null ? null : ['label' => 'Average Days to Convert', 'value' => $totals['average'], 'currency' => null, 'type' => 'number'],
            ])),
            notes: [
                "Each trial begun in the period, by the business's days. Converted: made active from it; Not Converted: its trial ended without it, or it was cancelled in its trial; In Trial: still in its trial today. Conversion Rate: those converted as a share of those whose trial is over; Average Days to Convert: from its trial's first day to the day it was made active.",
            ],
            chart: $periods ? ['label' => 'group', 'value' => 'trials'] : null,
        );
    }

    /** $row with its conversion rate and average days, and without the days added up. */
    private function rated(array $row): array
    {
        $over = $row['converted'] + $row['lost'];

        return [
            ...array_diff_key($row, ['days' => true]),
            'rate'    => $this->share($row['converted'], $over),
            'average' => $row['converted'] > 0 ? Decimal::round(bcdiv((string) $row['days'], (string) $row['converted'], 4), 1) : null,
        ];
    }
}
