<?php

namespace App\Services\Reports\Loyalty;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use Illuminate\Support\Collection;

/**
 * Reward Redemption (Doc 21 section 21.35 - Phase J3b): the rewards members
 * redeemed in a period, the points they took, and what became of them since -
 * cancelled, their code used or not - by reward, by programme, or by day,
 * week or month; with what the codes took off sales.
 */
class RewardRedemptionReport extends LoyaltyOfferReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['reward' => 'Reward', 'programme' => 'Programme', 'day' => 'Day', 'week' => 'Week', 'month' => 'Month'];

    /** What a reward gives. */
    private const KINDS = ['percentage' => 'Percentage Off', 'amount' => 'Amount Off', 'free_shipping' => 'Free Shipping', 'free_item' => 'Free Item', 'benefit' => 'Another Benefit'];

    private const COUNTED = ['redeemed', 'points', 'cancelled', 'used', 'unused'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by         = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'reward';
        $base       = $workspace->base_currency;
        $sees       = $this->seesSales();
        $timed      = $this->timed($by);
        $programmes = $this->loyalty->programmes($workspace, $this->narrowed($filters));
        $asked      = [$workspace, $programmes->keys()->all(), ...$this->instants($workspace, $filters)];
        $found      = $this->offers->rewards(...[...$asked, $timed ? 'part' : $by]);
        $rows       = $this->sorted($this->tallied($workspace, $filters, $by, $found, self::COUNTED, ['given'], fn (object $one) => $this->start($one, $by, $programmes)), $by, 'redeemed');
        $totals     = [...$this->counts($rows, self::COUNTED), ...$this->totals($rows, ['given']), 'members' => (int) $this->offers->rewards(...$asked)->first()?->members];
        $shown      = fn (array $row) => [...array_diff_key($row, $sees ? [] : ['given' => true]), 'share' => $this->share($row['redeemed'], $totals['redeemed'])];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Reward Redemption',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                ...($by === 'reward' ? [$this->column('programme', 'Programme'), $this->column('kind', 'Gives')] : []),
                $this->column('redeemed', 'Redeemed', 'number'),
                ...($timed ? [] : [$this->column('share', 'Share', 'percent'), $this->column('members', 'Members', 'number')]),
                $this->column('points', 'Points', 'number'),
                $this->column('cancelled', 'Cancelled Since', 'number'),
                $this->column('used', 'Codes Used', 'number'),
                $this->column('unused', 'Codes Not Used', 'number'),
                ...($sees ? [$this->column('given', 'Taken Off Sales', 'money', $base)] : []),
            ],
            rows: array_map($shown, $rows),
            totals: $rows === [] ? [] : ['group' => 'Total', ...$shown($totals)],
            summary: [
                $this->figure('Rewards Redeemed', $totals['redeemed']),
                $this->figure('Points', $totals['points']),
                $this->figure('Codes Not Used', $totals['unused']),
                ...($sees ? [$this->amount('Taken Off Sales', $totals['given'], $base)] : []),
            ],
            notes: [
                'A reward counts on the day it was redeemed. Cancelled Since are those of them cancelled since, their points given back - which Points Redeemed counts on the day of that.',
                'Codes Used and Codes Not Used are of the rewards given as a code, those cancelled aside. A code not used may be until its last day; some are past it. Another benefit is given by hand, without a code.',
                ...($sees ? ['Taken Off Sales is the discount the codes gave, in your base currency, whenever they were used: it is in your sales\' discounts already, and is no expense of its own.'] : []),
            ],
            chart: $this->chart($by, 'redeemed'),
        );
    }

    /** The start of $one's row: its programme, or a reward of it. */
    private function start(object $one, string $by, Collection $programmes): array
    {
        $programme = $this->programme($programmes->get($one->programme_id));

        return $by === 'reward'
            ? [...$programme, 'group' => $one->name, 'programme' => $programme['group'], 'kind' => self::KINDS[$one->kind] ?? $one->kind, 'members' => (int) $one->members]
            : [...$programme, 'members' => (int) $one->members];
    }
}
