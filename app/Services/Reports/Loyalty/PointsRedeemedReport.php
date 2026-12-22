<?php

namespace App\Services\Reports\Loyalty;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * Points Redeemed (Doc 21 section 21.35 - Phase J3a): the loyalty points
 * spent in a period, on sales and for rewards, and those given back since a
 * sale was credited or a reward cancelled; by what they were spent on, or by
 * programme, day, week or month - and, for whoever sees Sales' values, what
 * they took off the sales.
 */
class PointsRedeemedReport extends LoyaltyReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['source' => 'Spent On', 'programme' => 'Programme', 'day' => 'Day', 'week' => 'Week', 'month' => 'Month'];

    private const COUNTED = ['times', 'on_sales', 'rewards', 'redeemed', 'given_back'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by      = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'source';
        $base    = $workspace->base_currency;
        $sees    = $this->seesSales();
        $rows    = $this->sorted($by === 'source' ? $this->bySource($workspace, $filters) : $this->grouped($workspace, $filters, $by, $this->figures(...)), $by, 'redeemed');
        $rows    = in_array($by, self::PERIODS, true) ? $rows : array_values(array_filter($rows, fn (array $row) => $row['redeemed'] !== 0 || $row['given_back'] !== 0));
        $totals  = [...$this->counts($rows, self::COUNTED), 'worth' => Decimal::sum(array_column($rows, 'worth'))];
        $shown   = fn (array $row) => [
            ...array_diff_key($row, $sees ? [] : ['worth' => true]),
            'share' => $this->share($row['redeemed'], $totals['redeemed']), 'net' => $row['redeemed'] - $row['given_back'],
        ];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Points Redeemed',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('times', 'Times', 'number'),
                ...($by === 'source' ? [] : [$this->column('on_sales', 'On Sales', 'number'), $this->column('rewards', 'For Rewards', 'number')]),
                $this->column('redeemed', 'Points Redeemed', 'number'),
                ...($by === 'source' ? [$this->column('share', 'Share', 'percent')] : []),
                $this->column('given_back', 'Given Back', 'number'),
                $this->column('net', 'Net', 'number'),
                ...($sees ? [$this->column('worth', 'Taken Off Sales', 'money', $base)] : []),
            ],
            rows: array_map($shown, $rows),
            totals: $rows === [] ? [] : ['group' => 'Total', ...$shown($totals)],
            summary: [
                $this->figure('Points Redeemed', $totals['redeemed']),
                $this->figure('Given Back', $totals['given_back']),
                ...($sees ? [['label' => 'Taken Off Sales', 'value' => $totals['worth'], 'currency' => $base]] : []),
            ],
            notes: [
                'Points count on the day they were spent. Given Back are those returned as a sale was credited or voided, an order or a reward cancelled, on the day of that.',
                'What each reward took is in Reward Redemption.',
                ...($sees ? ['Taken Off Sales is the discount the points gave as they were spent, in your base currency: it is in your sales\' discounts already, and is no expense of its own.'] : []),
            ],
            chart: in_array($by, self::PERIODS, true) ? ['label' => 'group', 'value' => 'redeemed'] : null,
        );
    }

    /** By what they were spent on: the sales of each channel, and rewards. */
    private function bySource(Workspace $workspace, array $filters): array
    {
        $movements = $this->moved($workspace, $filters, 'programme')->flatten(1);

        return array_map(
            fn (string $channel, string $label) => ['group' => $label, ...$this->figures($movements->where('channel', $channel))],
            [...array_keys(self::CHANNELS), ''],
            [...array_values(self::CHANNELS), 'Rewards'],
        );
    }

    private function figures(Collection $movements): array
    {
        $spent = $movements->where('kind', 'redeemed');

        return [
            'times'      => (int) $spent->sum('times'),
            'on_sales'   => $this->points($spent->where('channel', '!=', ''), ['redeemed']),
            'rewards'    => $this->points($spent->where('channel', ''), ['redeemed']),
            'redeemed'   => $this->points($spent, ['redeemed']),
            'given_back' => $this->points($movements, ['given_back']),
            'worth'      => Decimal::sum($spent->map(fn (object $row) => Decimal::round((string) $row->worth))->all()),
        ];
    }
}
