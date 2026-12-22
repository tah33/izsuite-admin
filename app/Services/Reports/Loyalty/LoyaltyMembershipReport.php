<?php

namespace App\Services\Reports\Loyalty;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Loyalty Membership (Doc 21 section 21.35 - Phase J3a): who joined the
 * loyalty programmes in a period and whose membership was closed, by
 * programme or tier with how many members each has now, or by day, week or
 * month with how many there were at the end of each.
 */
class LoyaltyMembershipReport extends LoyaltyReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['programme' => 'Programme', 'tier' => 'Tier', 'day' => 'Day', 'week' => 'Week', 'month' => 'Month'];

    private const TWICE = 'A customer in two programmes is a member of each. One who joins again after closing counts again, as a new membership.';

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by       = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'programme';
        $narrowed = $this->narrowed($filters);
        $zone     = $this->calendar->timezone($workspace);
        $began    = CarbonImmutable::parse($filters['from'], $zone)->startOfDay()->utc();
        $joined   = $this->loyalty->joined($workspace, $narrowed, $filters['from'], $filters['to']);
        $closed   = $this->loyalty->closed($workspace, $narrowed, $began, CarbonImmutable::parse($filters['to'], $zone)->endOfDay()->utc())
            ->each(fn (object $row) => $row->day = CarbonImmutable::parse($row->minute, 'UTC')->setTimezone($zone)->toDateString());
        $standing = $this->loyalty->standing($workspace, $narrowed);
        $summary  = [
            $this->figure('Members Now', (int) $standing->sum(fn (object $row) => $row->active + $row->suspended)),
            $this->figure('Joined', (int) $joined->sum('members')),
            $this->figure('Closed', (int) $closed->sum('members')),
            $this->figure('Net Growth', (int) ($joined->sum('members') - $closed->sum('members'))),
        ];

        return in_array($by, self::PERIODS, true)
            ? $this->byPeriod($workspace, $filters, $by, $joined, $closed, $this->loyalty->openBefore($workspace, $narrowed, $filters['from'], $began), $summary)
            : $this->byGroup($workspace, $filters, $by, $joined, $closed, $standing, $summary);
    }

    /** Each programme, or each tier, with members now or a member who joined or left in the period. */
    private function byGroup(Workspace $workspace, array $filters, string $by, Collection $joined, Collection $closed, Collection $standing, array $summary): ReportTable
    {
        $programmes = $this->loyalty->programmes($workspace, $this->narrowed($filters));
        $starts     = $by === 'tier' ? $this->tierRows($workspace, $filters, $programmes) : $programmes->map($this->programme(...))->all();
        $found      = array_map(fn (Collection $rows) => $rows->groupBy(fn (object $row) => $this->keyOf($row, $by)), [$joined, $closed, $standing]);
        $rows       = [];

        foreach ($starts as $key => $start) {
            [$in, $out, $now] = array_map(fn (Collection $rows) => $rows->get($key, collect()), $found);
            $rows[]           = [
                ...$start, 'joined' => (int) $in->sum('members'), 'closed' => (int) $out->sum('members'), 'active' => (int) $now->sum('active'),
                'suspended' => (int) $now->sum('suspended'), 'members' => (int) $now->sum(fn (object $row) => $row->active + $row->suspended),
            ];
        }

        $rows   = array_values(array_filter($rows, fn (array $row) => $row['joined'] + $row['closed'] + $row['members'] > 0));
        $rows   = $by === 'tier' ? $rows : $this->sorted($rows, $by, 'members');
        $totals = $this->counts($rows, ['joined', 'closed', 'active', 'suspended', 'members']);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Loyalty Membership',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                ...($by === 'tier' ? [$this->column('programme', 'Programme')] : []),
                $this->column('joined', 'Joined', 'number'),
                $this->column('closed', 'Closed', 'number'),
                $this->column('active', 'Active Now', 'number'),
                $this->column('suspended', 'Suspended Now', 'number'),
                $this->column('members', 'Members Now', 'number'),
                $this->column('share', 'Share', 'percent'),
            ],
            rows: array_map(fn (array $row) => [...$row, 'share' => $this->share($row['members'], $totals['members'])], $rows),
            totals: $rows === [] ? [] : ['group' => 'Total', ...$totals, 'share' => $this->share($totals['members'], $totals['members'])],
            summary: $summary,
            notes: [
                "Joined and Closed are the period's. The members are those of today, whatever the period: Active ones, and Suspended ones, who neither earn nor redeem until they are reactivated.",
                self::TWICE,
                ...($by === 'tier' ? ['The tier is the one a member holds now, or held when the membership was closed.'] : []),
            ],
        );
    }

    /** Each period of the range that has begun: who joined and left in it, and how many members there were at its end. */
    private function byPeriod(Workspace $workspace, array $filters, string $by, Collection $joined, Collection $closed, int $before, array $summary): ReportTable
    {
        $today = $this->calendar->today($workspace)->toDateString();
        $in    = fn (Collection $rows) => $rows->groupBy(fn (object $row) => $this->period->bucket($row->day, $by, $filters['week_start'] ?? null))->map(fn (Collection $rows) => (int) $rows->sum('members'));
        $came  = $in($joined);
        $left  = $in($closed);
        $rows  = [];

        foreach ($this->periodRows($filters, $by, []) as $key => $row) {
            if (max($key, $filters['from']) <= $today) {
                $net     = $came->get($key, 0) - $left->get($key, 0);
                $before += $net;
                $rows[]  = ['group' => $row['group'], 'joined' => $came->get($key, 0), 'closed' => $left->get($key, 0), 'net' => $net, 'members' => $before];
            }
        }

        return new ReportTable(
            title: $filters['report_name'] ?? 'Loyalty Membership',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('joined', 'Joined', 'number'),
                $this->column('closed', 'Closed', 'number'),
                $this->column('net', 'Net Growth', 'number'),
                $this->column('members', 'Members', 'number'),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : ['group' => 'Total', ...$this->counts($rows, ['joined', 'closed', 'net']), 'members' => $before],
            summary: $summary,
            notes: ['Members are how many there were at the end of each period, active and suspended.', self::TWICE],
            chart: ['label' => 'group', 'value' => 'members'],
        );
    }
}
