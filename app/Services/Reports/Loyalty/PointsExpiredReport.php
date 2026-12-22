<?php

namespace App\Services\Reports\Loyalty;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use Illuminate\Support\Collection;

/**
 * Points Expired (Doc 21 section 21.35 - Phase J3a): the loyalty points lost
 * unspent in a period - past their day, or as a membership was closed - by
 * month, week or day, by programme, or by why they were lost; and how many
 * more expire in the next days.
 */
class PointsExpiredReport extends LoyaltyReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['month' => 'Month', 'week' => 'Week', 'day' => 'Day', 'programme' => 'Programme', 'reason' => 'Why'];

    /** Why points are lost unspent. */
    private const REASONS = ['lapsed' => 'Past Their Day', 'closed' => 'Membership Closed'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by      = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'month';
        $rows    = $this->sorted($by === 'reason' ? $this->byReason($workspace, $filters) : $this->grouped($workspace, $filters, $by, $this->figures(...)), $by, 'expired');
        $rows    = in_array($by, self::PERIODS, true) ? $rows : array_values(array_filter($rows, fn (array $row) => $row['expired'] !== 0));
        $totals  = $this->counts($rows, ['lapsed', 'closed', 'expired']);
        $soon    = $this->calendar->today($workspace)->addDays(self::SOON)->toDateString();
        $figures = fn (array $row) => [...($by === 'reason' ? array_diff_key($row, self::REASONS) : $row), 'share' => $this->share($row['expired'], $totals['expired'])];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Points Expired',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                ...($by === 'reason' ? [] : array_map(fn (string $key, string $label) => $this->column($key, $label, 'number'), array_keys(self::REASONS), self::REASONS)),
                $this->column('expired', 'Points Expired', 'number'),
                $this->column('share', 'Share', 'percent'),
            ],
            rows: array_map($figures, $rows),
            totals: $rows === [] ? [] : ['group' => 'Total', ...$figures($totals)],
            summary: [
                $this->figure('Points Expired', $totals['expired']),
                $this->figure('Expiring in the Next '.self::SOON.' Days', $this->loyalty->expiringBy($workspace, $this->narrowed($filters), $soon)),
            ],
            notes: [
                'Past Their Day are points not spent by the day they expired on. Membership Closed are those a member still had as the membership was closed, points not available yet among them.',
                'Those expiring in the next '.self::SOON.' days are counted from today, whatever the period, as long as they are not spent first.',
            ],
            chart: in_array($by, self::PERIODS, true) ? ['label' => 'group', 'value' => 'expired'] : null,
        );
    }

    private function byReason(Workspace $workspace, array $filters): array
    {
        $figures = $this->figures($this->moved($workspace, $filters, 'programme')->flatten(1));

        return array_map(fn (string $kind, string $label) => ['group' => $label, 'expired' => $figures[$kind]], array_keys(self::REASONS), self::REASONS);
    }

    private function figures(Collection $movements): array
    {
        $lost = array_map(fn (string $kind) => $this->points($movements, [$kind]), array_combine(array_keys(self::REASONS), array_keys(self::REASONS)));

        return [...$lost, 'expired' => array_sum($lost)];
    }
}
