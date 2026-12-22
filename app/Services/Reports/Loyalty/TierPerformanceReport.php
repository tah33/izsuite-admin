<?php

namespace App\Services\Reports\Loyalty;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * Loyalty Tier Performance (Doc 21 section 21.35 - Phase J3a): each tier's
 * members now, what they bought in a period and the points they earned and
 * redeemed, and how many moved into it and out of it - by the tier each
 * member holds now, those of no tier too.
 */
class TierPerformanceReport extends LoyaltyReport
{
    private const COUNTED = ['members', 'sales', 'earned', 'redeemed', 'moved_in', 'moved_out'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $base     = $workspace->base_currency;
        $sees     = $this->seesSales();
        $narrowed = $this->narrowed($filters);
        $keyed    = fn (Collection $rows) => $rows->groupBy(fn (object $row) => $this->keyOf($row, 'tier'));
        $standing = $keyed($this->loyalty->standing($workspace, $narrowed));
        $sales    = $keyed($this->loyalty->sales($workspace, $narrowed, $filters['from'], $filters['to']));
        $points   = $this->moved($workspace, $filters, 'tier');
        $moves    = $this->loyalty->moves($workspace, $narrowed, $filters['from'], $filters['to']);
        $rows     = [];

        foreach ($this->tierRows($workspace, $filters, $this->loyalty->programmes($workspace, $narrowed)) as $key => $start) {
            $found = $points->get($key, collect());
            $row   = [
                'members'   => (int) $standing->get($key, collect())->sum(fn (object $row) => $row->active + $row->suspended),
                'sales'     => (int) $sales->get($key, collect())->sum('sales'),
                'spent'     => Decimal::round((string) ($sales->get($key)?->first()->spent ?? '0')),
                'earned'    => $this->points($found, self::EARNED),
                'redeemed'  => $this->points($found, ['redeemed']),
                'moved_in'  => (int) $moves->filter(fn (object $move) => "{$move->programme_id}:{$move->to_tier_id}" === $key)->sum('moves'),
                'moved_out' => (int) $moves->filter(fn (object $move) => "{$move->programme_id}:{$move->from_tier_id}" === $key)->sum('moves'),
            ];

            // A tier shows though it is empty; members of no tier only where there are any.
            if (! str_ends_with($key, ':') || array_filter(array_intersect_key($row, array_flip(self::COUNTED))) !== []) {
                $rows[] = [...$start, ...$row];
            }
        }

        $totals = [...$this->counts($rows, self::COUNTED), 'spent' => Decimal::sum(array_column($rows, 'spent'))];
        $shown  = fn (array $row) => [
            ...array_diff_key($row, $sees ? [] : ['spent' => true]), 'share' => $this->share($row['members'], $totals['members']),
            ...($sees ? ['average' => $this->averaged($row['spent'], $row['sales'])] : []),
        ];
        $placed = array_sum(array_column(array_filter($rows, fn (array $row) => $row['group'] !== self::NO_TIER), 'members'));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Loyalty Tier Performance',
            period: $this->scope($filters),
            columns: [
                $this->column('group', 'Tier'),
                $this->column('programme', 'Programme'),
                $this->column('members', 'Members Now', 'number'),
                $this->column('share', 'Share', 'percent'),
                $this->column('sales', 'Sales', 'number'),
                ...($sees ? [$this->column('spent', 'Spending', 'money', $base), $this->column('average', 'Average Sale', 'money', $base)] : []),
                $this->column('earned', 'Points Earned', 'number'),
                $this->column('redeemed', 'Points Redeemed', 'number'),
                $this->column('moved_in', 'Moved In', 'number'),
                $this->column('moved_out', 'Moved Out', 'number'),
            ],
            rows: array_map($shown, $rows),
            totals: $rows === [] ? [] : ['group' => 'Total', ...$shown($totals)],
            summary: [
                $this->figure('Members Now', $totals['members']),
                $this->figure('In a Tier', $placed),
                ...($sees ? [['label' => 'Spending', 'value' => $totals['spent'], 'currency' => $base]] : []),
                $this->figure('Tier Changes', $totals['moved_in']),
            ],
            notes: [
                'What the members of each tier bought and did in the period - by the tier each holds now, whatever it was then.',
                'Sales are those that gave points; Spending is what earned them, before tax, less what was credited since - as the tiers measure it.',
                'Moved In and Moved Out are the changes of tier in the period, from and to No Tier too. A new member starts without one.',
            ],
        );
    }
}
