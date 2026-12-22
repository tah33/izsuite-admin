<?php

namespace App\Services\Reports\Loyalty;

use App\Models\User\LoyaltyProgramme;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * Outstanding Loyalty Points (Doc 21 section 21.35 - Phase J3a): the points
 * members hold today, available and still to become so, by programme, by tier
 * or by when they expire - and what they would take off sales if all were
 * redeemed, at each programme's rate. An estimate: points are no debt.
 */
class OutstandingPointsReport extends LoyaltyReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['programme' => 'Programme', 'tier' => 'Tier', 'expiry' => 'Expire In'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by         = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'programme';
        $base       = $workspace->base_currency;
        $today      = $this->calendar->today($workspace);
        $programmes = $this->loyalty->programmes($workspace, $this->narrowed($filters));
        $standing   = $this->loyalty->standing($workspace, $this->narrowed($filters));
        $rows       = array_values(array_filter(match ($by) {
            'expiry' => $this->byExpiry($workspace, $filters, $programmes, $standing),
            default  => $this->byGroup($workspace, $filters, $by, $programmes, $standing),
        }, fn (array $row) => $row['points'] > 0));
        $rows   = $by === 'programme' ? $this->sorted($rows, $by, 'points') : $rows;
        $worth  = array_filter(array_column($rows, 'worth'), fn (?string $worth) => $worth !== null);
        $totals = [
            ...$this->counts($rows, ['available', 'pending', 'points']),
            'members' => (int) $standing->sum('holders'),
            'worth'   => $worth === [] ? null : Decimal::sum($worth),
        ];
        $shown = fn (array $row) => [...($by === 'expiry' ? array_diff_key($row, ['available' => true, 'pending' => true]) : $row), 'share' => $this->share($row['points'], $totals['points'])];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Outstanding Loyalty Points',
            period: 'As they stand on '.$this->day($today->toDateString(), $filters).$this->ofProgramme($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                ...($by === 'tier' ? [$this->column('programme', 'Programme')] : []),
                $this->column('members', 'Members', 'number'),
                ...($by === 'expiry' ? [] : [$this->column('available', 'Available', 'number'), $this->column('pending', 'Not Available Yet', 'number')]),
                $this->column('points', 'Points', 'number'),
                $this->column('share', 'Share', 'percent'),
                $this->column('worth', 'Worth If Redeemed', 'money', $base),
            ],
            rows: array_map($shown, $rows),
            totals: $rows === [] ? [] : ['group' => 'Total', ...$shown($totals)],
            summary: [
                $this->figure('Outstanding Points', $totals['points']),
                ...($totals['worth'] === null ? [] : [['label' => 'Worth If Redeemed', 'value' => $totals['worth'], 'currency' => $base]]),
                $this->figure('Members with Points', $totals['members']),
                $this->figure('Expiring in the Next '.self::SOON.' Days', $this->loyalty->expiringBy($workspace, $this->narrowed($filters), $today->addDays(self::SOON)->toDateString())),
            ],
            notes: [
                'The points members hold today, suspended ones too. Those not available yet are of sales not paid for, or whose days to return are not past.',
                "Worth If Redeemed is an estimate of what they would take off sales, at each programme's rate; some expire unspent. It is no debt, and is not in your accounts.",
                ...($by === 'expiry' ? ['A member whose points expire in different months counts in each, and once in the total.'] : []),
            ],
        );
    }

    /** Each programme, or each tier. */
    private function byGroup(Workspace $workspace, array $filters, string $by, Collection $programmes, Collection $standing): array
    {
        $starts = $by === 'tier' ? $this->tierRows($workspace, $filters, $programmes) : $programmes->map($this->programme(...))->all();
        $found  = $standing->groupBy(fn (object $row) => $this->keyOf($row, $by));

        return array_map(function (array $start, int|string $key) use ($found, $programmes) {
            $held      = $found->get($key, collect());
            $available = (int) $held->sum('available');
            $pending   = (int) $held->sum('pending');

            return [
                ...$start, 'members' => (int) $held->sum('holders'), 'available' => $available, 'pending' => $pending, 'points' => $available + $pending,
                'worth' => $this->worth($programmes->get((int) $key), $available + $pending),
            ];
        }, $starts, array_keys($starts));
    }

    /** By the month they expire in, those that never do, and last those not available yet, which have no day. */
    private function byExpiry(Workspace $workspace, array $filters, Collection $programmes, Collection $standing): array
    {
        $months = $this->loyalty->expiring($workspace, $this->narrowed($filters))->groupBy(fn (object $row) => $row->month ?? '')->sortKeys();
        $row    = fn (string $label, Collection $held, string $members, string $points) => [
            'group'     => $label,
            'members'   => (int) $held->sum($members),
            'available' => $points === 'points' ? (int) $held->sum($points) : 0,
            'pending'   => $points === 'pending' ? (int) $held->sum($points) : 0,
            'points'    => (int) $held->sum($points),
            'worth'     => $held->reduce(fn (?string $sum, object $one) => $this->plus($sum, $this->worth($programmes->get($one->programme_id), (int) $one->{$points})), null),
        ];

        return [
            ...$months->except('')->map(fn (Collection $held, string $month) => $row($this->period->label("{$month}-01", 'month'), $held, 'members', 'points'))->values()->all(),
            $row('Never', $months->get('', collect()), 'members', 'points'),
            $row('Not Available Yet', $standing->groupBy('programme_id')->map(fn (Collection $held, int $id) => (object) ['programme_id' => $id, 'waiting' => $held->sum('waiting'), 'pending' => $held->sum('pending')])->values(), 'waiting', 'pending'),
        ];
    }

    /** What $points come to at $programme's rate, rounded down to the cent as redeeming them is - none where they are not redeemed on sales. */
    private function worth(?LoyaltyProgramme $programme, int $points): ?string
    {
        return $programme && $programme->redeem_points && $programme->redeem_value !== null
            ? bcdiv(bcmul((string) $points, (string) $programme->redeem_value, 8), (string) $programme->redeem_points, 2)
            : null;
    }

    /** Two amounts together, either of which may be none. */
    private function plus(?string $a, ?string $b): ?string
    {
        return $a === null || $b === null ? $a ?? $b : $this->add($a, $b);
    }
}
