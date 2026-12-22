<?php

namespace App\Services\Reports\Loyalty;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use Illuminate\Support\Collection;

/**
 * Points Earned (Doc 21 section 21.35 - Phase J3a): the loyalty points given
 * in a period - on sales, for joining and birthdays, by the team, a journey
 * or a referral - and those taken back; by how they were earned, or by
 * programme, day, week or month. The same points as Loyalty's Overview has.
 */
class PointsEarnedReport extends LoyaltyReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['source' => 'How', 'programme' => 'Programme', 'day' => 'Day', 'week' => 'Week', 'month' => 'Month'];

    /** The points earned otherwise than by a sale. */
    private const OCCASIONS = ['joining' => 'For Joining', 'birthday' => 'For Birthdays', 'by_hand' => 'Added by Your Team', 'journey' => 'Given by a Journey', 'referral' => 'For a Referral'];

    private const LOST = ['taken_back', 'taken_away'];

    private const NOTES = [
        'Points count on the day they were earned: a sale\'s as it is issued, though they can be spent only once they are made available - paid for, its days to return past.',
        'Taken Back are the points of sales credited or voided, and those your team took away. Points that expired are in Points Expired, those spent in Points Redeemed.',
    ];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'source';

        return $by === 'source' ? $this->bySource($workspace, $filters) : $this->byGroup($workspace, $filters, $by);
    }

    /** By how they were earned: the sales of each channel, then what else gave them. */
    private function bySource(Workspace $workspace, array $filters): ReportTable
    {
        $movements = $this->moved($workspace, $filters, 'programme')->flatten(1);
        $rows      = [];

        foreach (self::CHANNELS as $channel => $label) {
            $found  = $movements->where('channel', $channel);
            $rows[] = ['group' => $label, 'earned' => $this->points($found, ['sale']), 'taken_back' => $this->points($found, ['taken_back'])];
        }

        foreach (self::OCCASIONS as $kind => $label) {
            $rows[] = ['group' => $label, 'earned' => $this->points($movements, [$kind]), 'taken_back' => $kind === 'by_hand' ? $this->points($movements, ['taken_away']) : 0];
        }

        $rows   = $this->sorted(array_filter($rows, fn (array $row) => $row['earned'] !== 0 || $row['taken_back'] !== 0), 'source', 'earned');
        $totals = $this->counts($rows, ['earned', 'taken_back']);
        $figure = fn (array $row) => [...$row, 'share' => $this->share($row['earned'], $totals['earned']), 'net' => $row['earned'] - $row['taken_back']];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Points Earned',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS['source']),
                $this->column('earned', 'Points Earned', 'number'),
                $this->column('share', 'Share', 'percent'),
                $this->column('taken_back', 'Taken Back', 'number'),
                $this->column('net', 'Net', 'number'),
            ],
            rows: array_map($figure, $rows),
            totals: $rows === [] ? [] : ['group' => 'Total', ...$figure($totals)],
            summary: $this->headline($totals),
            notes: self::NOTES,
        );
    }

    /** By programme, or every period of the range: the ways they were earned in columns. */
    private function byGroup(Workspace $workspace, array $filters, string $by): ReportTable
    {
        $rows = $this->sorted($this->grouped($workspace, $filters, $by, fn (Collection $found) => [
            'on_sales'   => $this->points($found, ['sale']),
            'occasions'  => $this->points($found, ['joining', 'birthday']),
            'bonus'      => $this->points($found, ['by_hand', 'journey', 'referral']),
            'earned'     => $this->points($found, self::EARNED),
            'taken_back' => $this->points($found, self::LOST),
        ]), $by, 'earned');
        $rows   = $by === 'programme' ? array_values(array_filter($rows, fn (array $row) => $row['earned'] !== 0 || $row['taken_back'] !== 0)) : $rows;
        $totals = $this->counts($rows, ['on_sales', 'occasions', 'bonus', 'earned', 'taken_back']);
        $net    = fn (array $row) => [...$row, 'net' => $row['earned'] - $row['taken_back']];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Points Earned',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('on_sales', 'On Sales', 'number'),
                $this->column('occasions', 'Joining and Birthdays', 'number'),
                $this->column('bonus', 'Bonus Points', 'number'),
                $this->column('earned', 'Points Earned', 'number'),
                $this->column('taken_back', 'Taken Back', 'number'),
                $this->column('net', 'Net', 'number'),
            ],
            rows: array_map($net, $rows),
            totals: $rows === [] ? [] : ['group' => 'Total', ...$net($totals)],
            summary: $this->headline($totals),
            notes: [...self::NOTES, 'Bonus Points are those added by your team, a journey or a referral.'],
            chart: in_array($by, self::PERIODS, true) ? ['label' => 'group', 'value' => 'earned'] : null,
        );
    }

    private function headline(array $totals): array
    {
        return [$this->figure('Points Earned', $totals['earned']), $this->figure('Taken Back', $totals['taken_back']), $this->figure('Net', $totals['earned'] - $totals['taken_back'])];
    }
}
